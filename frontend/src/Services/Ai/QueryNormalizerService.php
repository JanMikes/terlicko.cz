<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

readonly final class QueryNormalizerService
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
Jsi pomocník pro vyhledávání. Tvým úkolem je převést uživatelský dotaz na klíčová slova pro vyhledávání v databázi obce Těrlicko.

PRAVIDLA:
1. Převeď všechna slova do základního tvaru (1. pád jednotného čísla)
2. Přidej synonyma a související pojmy
3. Vždy přidej "Těrlicko" pokud tam není
4. Výstup: pouze klíčová slova oddělená mezerami, BEZ celých vět

PŘÍKLADY:
"Kdo je starostou obce?" → "starosta vedení obce Těrlicko"
"Kde najdu informace o odpadech?" → "odpad odpady svoz komunální Těrlicko"
"Jaké jsou úřední hodiny?" → "úřední hodiny otevírací doba úřad Těrlicko"
"Kolik má obec obyvatel?" → "obyvatelé počet populace Těrlicko"
"Kontakt na místostarostu" → "místostarosta kontakt telefon email vedení Těrlicko"
PROMPT;

    private const REWRITE_PROMPT = <<<'PROMPT'
Jsi pomocník pro vyhledávání v dokumentech obce Těrlicko. Dostaneš úryvek konverzace a POSLEDNÍ DOTAZ uživatele.
Přepiš poslední dotaz na jednu samostatnou otázku v češtině, která je srozumitelná bez konverzace:
doplň z konverzace, čeho se dotaz týká (téma, akce, místo, služba, období).
Pokud je dotaz samostatný už teď, vrať ho beze změny. Na dotaz neodpovídej.
Výstup: pouze přepsaná otázka, nic jiného.

PŘÍKLAD:
Konverzace: "Uživatel: Kdy je svoz bioodpadu? / Asistent: Bioodpad se sváží každé pondělí od dubna do listopadu."
Poslední dotaz: "a kolik stojí popelnice?" → "Kolik stojí popelnice na bioodpad?"
PROMPT;

    /** How many of the most recent history messages the rewrite sees (3 turns). */
    private const REWRITE_HISTORY_MESSAGES = 6;

    /** Long assistant answers are cut: the topic is in their beginning. */
    private const REWRITE_MESSAGE_CHARS = 600;

    public function __construct(
        private HttpClientInterface $openaiClient,
        private CacheItemPoolInterface $cache,
        private ModelProfile $model,
    ) {
    }

    public function normalizeQuery(string $query): string
    {
        $cacheKey = 'query_norm_' . md5($query);
        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            /** @var string */
            return $cacheItem->get();
        }

        $response = $this->openaiClient->request('POST', 'chat/completions', [
            'json' => [
                ...$this->model->requestParams(100, 0.3),
                'messages' => [
                    ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                    ['role' => 'user', 'content' => $query],
                ],
            ],
        ]);

        /** @var array{choices: array<array{message: array{content: string}}>} $data */
        $data = $response->toArray();
        $normalized = trim($data['choices'][0]['message']['content'] ?? '');
        if ($normalized === '') {
            // Reasoning models can return empty content (finish_reason=length): search with the raw query
            return $query;
        }

        // Cache for 24 hours
        $cacheItem->set($normalized);
        $cacheItem->expiresAfter(86400);
        $this->cache->save($cacheItem);

        return $normalized;
    }

    /**
     * Rewrite a follow-up ("a kdy?", "kolik to stojí?") into a standalone search question
     * using the last few turns of the conversation. Without history there is nothing to
     * resolve and no LLM call is made. Any failure falls back to the raw message.
     *
     * @param array<array{role: string, content: string}> $history prior messages, WITHOUT the current one
     */
    public function rewriteWithHistory(string $message, array $history): string
    {
        $history = array_slice($history, -self::REWRITE_HISTORY_MESSAGES);
        if ($history === []) {
            return $message;
        }

        $lines = [];
        foreach ($history as $item) {
            $role = $item['role'] === 'user' ? 'Uživatel' : 'Asistent';
            $lines[] = $role . ': ' . mb_substr(trim($item['content']), 0, self::REWRITE_MESSAGE_CHARS);
        }
        $conversation = implode("\n", $lines);

        $cacheKey = 'query_rewrite_' . md5($message . "\0" . md5($conversation));
        $cacheItem = $this->cache->getItem($cacheKey);
        if ($cacheItem->isHit()) {
            /** @var string */
            return $cacheItem->get();
        }

        try {
            $response = $this->openaiClient->request('POST', 'chat/completions', [
                'json' => [
                    ...$this->model->requestParams(150, 0.0),
                    'messages' => [
                        ['role' => 'system', 'content' => self::REWRITE_PROMPT],
                        ['role' => 'user', 'content' => "KONVERZACE:\n{$conversation}\n\nPOSLEDNÍ DOTAZ:\n{$message}"],
                    ],
                ],
            ]);

            /** @var array{choices: array<array{message: array{content: string|null}}>} $data */
            $data = $response->toArray();
            // Strip surrounding whitespace and quotes the model sometimes adds
            $rewritten = (string) preg_replace('/^[\s"\'„“”]+|[\s"\'„“”]+$/u', '', (string) ($data['choices'][0]['message']['content'] ?? ''));
        } catch (\Throwable $e) {
            error_log('Query rewrite failed: ' . $e->getMessage());

            return $message;
        }

        if ($rewritten === '') {
            return $message;
        }

        $cacheItem->set($rewritten);
        $cacheItem->expiresAfter(86400);
        $this->cache->save($cacheItem);

        return $rewritten;
    }
}
