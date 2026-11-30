## Overview

The **City AI Chatbot** provides citizens with accurate, cited answers based on official city documents and website content.  
It uses a **Retrieval-Augmented Generation (RAG)** architecture built around the existing Symfony application, OpenAI API, and PostgreSQL with the **pgvector** extension.

---

## Goals

- Deliver concise, verified answers about city services.
- Retrieve responses from official documents and website text.
- Automatically stay up to date with newly published materials.
- Maintain chat persistence across page reloads.
- Control usage with rate limiting for anonymous visitors.
- Keep the chatbot accessible on every page via a modal.

---

## Core Components

### 1. **Symfony Application**
- Main web application and user interface.
- Hosts:
    - Chat API endpoints (`/chat/start`, `/chat/{cid}/messages`, `/chat/{cid}` (GET), `/chat/{cid}/end`).
- Provides the chat widget as a **Symfony UX component** (`<twig:ChatWidget/>`), embedded once in the base template.

### 2. **Ingestion Worker**
- Console command (`bin/console ai:ingest`) that updates the knowledge base.
- Extracts PDF files directly from Strapi upload API via `FileExtractor` service.
- Extracts web content (aktuality, sekce, uredni deska, kalendar akci) directly from Strapi via `AiContentExtractor` service.
- Extracts text from images using OpenAI Vision OCR via `ImageOcrService`.
- Parses PDF text using `smalot/pdfparser` library.
- Splits content into semantic chunks and generates embeddings using **OpenAI text-embedding-3-small**.
- Saves chunks and embeddings into PostgreSQL with **pgvector** for semantic search.

### 3. **Database Layer**
- Uses the existing **PostgreSQL** database with **pgvector** extension.
- Tables for:
    - `documents` and `chunks` metadata.
    - `embeddings` vectors.
    - `conversations` and `messages` for persistent chat.
- Redis instance for rate-limiting counters.

### 4. **Retrieval and Chat Service**
- Performs hybrid search combining:
    - Vector similarity search (pgvector).
    - Keyword or BM25-style lexical search.
- Merges and ranks top chunks to build contextual answers.
- Includes Czech language query normalization and expansion via `QueryNormalizerService`.
- Calls **OpenAI GPT-4o-mini** (default) or **GPT-4o** for generation.
- Streams model responses and citations to the user interface.

### 5. **Frontend Chat Widget**
- Implemented as a reusable **Symfony UX component** mounted globally.
- Stimulus controller handles:
    - Modal open/close.
    - Message streaming (SSE).
    - Conversation persistence using `localStorage`.
    - End conversation actions and cooldown handling.

---

## Data Flow Summary

1. The ingestion command (`bin/console ai:ingest`) fetches data directly from Strapi:
    - PDF files via `FileExtractor` (Strapi upload API).
    - Web content via `AiContentExtractor` (aktuality, sekce, uredni deska, kalendar akci).
    - Image files via `FileExtractor` + OCR via `ImageOcrService` (OpenAI Vision).
2. Extracted and chunked text is embedded via OpenAI and stored in PostgreSQL (pgvector).
3. When a user sends a message:
    - Symfony backend retrieves relevant chunks from the vector database.
    - Builds a context and sends it to OpenAI for an answer.
    - Streams the generated response back to the chat widget.
4. The assistant always includes **citations** pointing to the original source (URL and page).

---

## Curated answers ("Terka – otázky a odpovědi")

- Strapi collection type `terka-faq` (draft & publish). Used only by the chat, never rendered on the website.
  Fields: `Otazka` (citizen-style question), `Odpoved` (markdown), `Klicova_slova` (synonyms), `Kategorie`,
  `Platnost_do` (after this day the answer is not used), `Zdroj_url` (page or document the answer cites).
- Every published, non-expired entry is its own document (`ai_documents.type = 'faq'`, metadata type `faq`),
  chunk text `Otázka: … / Odpověď: … / Klíčová slova: …`.
- Citation URL: `Zdroj_url` (absolute, or a path on terlicko.cz) else the homepage, plus `#terka-faq-<documentId>`.
  The fragment keeps the FAQ document apart from the cited page's own document; browsers ignore it, so the link never 404s.
- Ranking: RRF score ×1.15 (web pages ×1.1), counted as official content in the "web page in top 5" fallback.
  Context label "ověřená odpověď úřadu"; the system prompt treats it as the most reliable source unless a newer one contradicts it.
- If Strapi refuses `/api/terka-faqs` (403/404: not deployed yet, token without permission) the ingest goes on and keeps
  the indexed answers. Strapi's bootstrap grants find/findOne to every custom API token that can read aktuality.

## Instant re-index (Strapi webhook → `ai:ingest-pending`)

1. Strapi calls `POST /webhook/strapi-clear-cache` (entry.* and media.* events). Besides clearing the cache, the controller
   only inserts a row into `ai_reindex_requests` (content type + documentId, or the media URL). Nothing heavy runs in the web request.
2. Cron runs `bin/console ai:ingest-pending` every 5 minutes in the ingest job container. Empty queue = immediate exit.
3. Per changed content type: re-extract that type, ingest every item (unchanged ones skipped by content hash, so only the
   changed entry is embedded), delete documents of that type that disappeared (unpublished, hidden, expired, deleted;
   guarded against an empty/truncated Strapi answer), ingest attachments of changed entries (PDF parsing in the isolated child process).
   Media events: a file deleted from the media library is removed from the index; a new/changed file is ingested.
4. Failed runs are retried (max 3 attempts per request); a Postgres advisory lock keeps it and the nightly `ai:ingest` from running in parallel.
5. The nightly full `ai:ingest` stays the safety net (e.g. files left by an unpublished entry, URL changes from a renamed menu item).

---

## Conversation Persistence

- Each visitor is identified by a **guest_id** cookie.
- Conversations have a unique **conversation_id** stored in `localStorage`.
- Reloading the page restores the previous chat history.
- “End conversation” clears stored IDs and starts a new session.
- Conversations and messages are persisted in PostgreSQL for continuity and analytics.
- **Retention: 24 months** (product owner decision). `bin/console ai:purge-conversations`
  (default `--older-than="24 months"`, `--dry-run` only counts, `--batch-size=500`) deletes conversations
  whose **last activity** (latest of `started_at`, `ended_at`, newest message, newest feedback on one of its
  messages) is strictly older than the cutoff, together with their messages and feedback (DB cascades), plus
  `ai_offtopic_violations` older than the cutoff (they reference only the guest id). It refuses a period
  under 30 days. Runs nightly from the server cron (lily.srv `apps/terlicko/cron.d/terlicko`).
  Consequence: the monthly usage report (`docs/ai-usage-report`) cannot cover months older than 24 months.
  The chat widget footer tells visitors: "Konverzace uchováváme 24 měsíců pro zlepšování asistentky."

## Quality evaluation (weekly, monitored)

`bin/console ai:eval questions.json out.jsonl [-m model[@effort]]... -j judge@effort [--metrics-file=PATH]`
runs a question set through the production retrieval + prompt and lets a judge model grade each answer.
Without `-m` it evaluates the configured chat model (`AI_CHAT_MODEL` / `AI_CHAT_REASONING_EFFORT`).
The question set holds citizens' messages: it lives on the server only, never in this repository.

`--metrics-file` writes a Prometheus textfile-collector file (temp file + rename, mode 0644), gauges
labelled `model`. A row with an API error or an unusable judge verdict is an error and is left out of
every ratio; a ratio with an empty denominator is `NaN`.

| Metric | Definition |
|---|---|
| `terlicko_ai_eval_answer_quality` | over questions whose context contained the answer: `sum(correct) / (2*n)` = `(2*full + partial) / (2*n)` |
| `terlicko_ai_eval_unsupported_answer_ratio` | over all graded questions: share where the context did NOT contain the answer and the bot did not refuse, did not ask a clarifying question, and `grounded < 2` (a `grounded = 2` non-refusal only says what the context says, or gives the allowed office referral) |
| `terlicko_ai_eval_grounded_ratio` | over all graded questions: share with `grounded = 2` |
| `terlicko_ai_eval_refusal_when_answerable_ratio` | over questions whose context contained the answer: share refused |
| `terlicko_ai_eval_questions_total` / `_errors_total` | questions in the run / failed ones |
| `terlicko_ai_eval_last_success_timestamp_seconds` / `_duration_seconds` | when the run completed / how long it took |

The file is written only when the run completed and no model has more failed questions than
`--max-error-ratio` (default 0.2) or zero graded answers; otherwise the command exits 1 and the old file
stays, so `last_success` goes stale. The server alerts (lily.srv) fire on answer quality < 0.90,
unsupported answers > 0.03, and no successful run for 8 days.

---

## Rate Limiting

- Implemented with Symfony’s **RateLimiter** component using Redis.
- Based on a combination of:
    - `guest_id` cookie.
    - User IP address.
- Default configuration:
    - 10 messages per minute (burst 3).
    - 100 messages per day.
    - 12 new conversations per hour.
- Returns HTTP `429` with cooldown time if limits are exceeded.

---

## Security & Privacy

- No authentication required; all users are anonymous.
- `guest_id` stored as an HttpOnly, SameSite cookie.
- Chat data is deleted 24 months after the last activity (`ai:purge-conversations`, nightly).
- Input moderated via OpenAI moderation API.
- Prompt-injection and unsafe text sanitized before processing.

---

## Key Technologies

| Layer | Technology | Purpose |
|-------|-------------|----------|
| Web Framework | **Symfony 7** | Main app, APIs, frontend |
| Frontend | **Twig + Stimulus + Symfony UX** | Modal chat interface |
| Database | **PostgreSQL + pgvector** | Document and vector storage |
| Cache / Limits | **Redis** | Rate limiter, session cache |
| Embeddings | **OpenAI text-embedding-3-small** | Semantic search vectors |
| LLM | **OpenAI GPT-4o-mini / GPT-4o** | Response generation |
| Streaming | **Server-Sent Events (SSE)** | Real-time chat updates |

---

## Deployment Notes

- The chatbot runs within the existing Symfony app.
- The ingestion worker can run as a console command or background job.
- PostgreSQL must have **pgvector** installed and indexed.
- Environment variables:
    - `OPENAI_API_KEY`
    - `DATABASE_URL`
    - `REDIS_HOST` / `REDIS_PORT`

---

## Summary

The chatbot combines city-published information with OpenAI’s language models using a RAG pipeline built entirely around Symfony and PostgreSQL.  
It provides reliable, cited answers, runs cost-efficiently, and integrates seamlessly with the existing website through a single reusable modal component.
