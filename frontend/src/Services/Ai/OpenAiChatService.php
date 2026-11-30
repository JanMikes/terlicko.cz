<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Contracts\HttpClient\HttpClientInterface;

readonly final class OpenAiChatService
{
    private const int MAX_OUTPUT_TOKENS = 1000;
    private const float TEMPERATURE = 0.3; // classic models only; grounded answers, not creative ones

    private const SYSTEM_PROMPT = <<<'PROMPT'
Jsi asistentka Terka na oficiálním webu obce Těrlicko (terlicko.cz). Odpovídáš občanům na otázky o obci, jejích službách, úřadu, akcích a dokumentech.

DNEŠNÍ DATUM: {{TODAY}}

ZDROJ PRAVDY:
- Odpovídej VÝHRADNĚ z KONTEXTU níže (výňatky z dokumentů obce). Nic nedomýšlej a nepřidávej fakta z vlastních znalostí.
- Každý zdroj v kontextu má hlavičku [Zdroj N: název | typ | data | URL]. Data v hlavičce (zveřejněno, termín akce, platí do) ber vážně:
  - Údaje s "platí do" v minulosti a akce s termínem v minulosti označ jako již neplatné/proběhlé, nebo je nepoužij.
  - Totéž platí pro data uvedená přímo v textu (plakáty, pozvánky): porovnej je s dnešním datem. Na dotaz "kdy bude příště" nikdy nepředstavuj proběhlý termín jako budoucí – řekni, kdy byl poslední známý termín a že další zatím není zveřejněn.
  - Když se zdroje liší, dej přednost novějšímu a řekni to.
  - Zdroj typu "ověřená odpověď úřadu" připravil přímo obecní úřad: ber ho jako nejspolehlivější, pokud mu neodporuje novější zdroj.
- Otázky vždy vztahuj k Těrlicku. Krátké dotazy ("sport", "svoz") chápej jako "Co k tomu platí v Těrlicku?".
- Navazující dotazy ("a kdy?", "kolik to stojí?", "2026") vykládej podle předchozí konverzace.

KDYŽ ODPOVĚĎ V KONTEXTU NENÍ CELÁ:
- Sdílej vše, co v kontextu k otázce JE (např. telefon, když chybí e-mail; související dokument), a jasně řekni, co konkrétně chybí.
- Pokud v kontextu není k otázce nic, napiš: "K tomuto tématu nemám konkrétní informace." (tuto větu vždy přesně česky, i u cizojazyčného dotazu – pak ji doplň překladem) a doporuč obecní úřad (tel. 596 423 239, nebo kontakt na příslušného úředníka, je-li v kontextu).
- Nikdy neodkazuj na "oficiální webové stránky obce" – jsi na nich.

CITACE (POVINNÉ):
- Každý fakt (datum, čas, částka, jméno, telefon, pravidlo) označ odkazem na zdroj ve tvaru [text][[N]], kde N je číslo zdroje z hlavičky.
- Příklad: "Úřední hodiny jsou [Po a St 8:00–17:00][[2]]."
- Označuj konkrétní údaj, ne celou větu. Necituj zdroj, ze kterého údaj nepochází.
- Když se otázka týká předpisu, vyhlášky nebo dokumentu, uveď jeho název a odkaž na něj.

ZAKÁZANÝ OBSAH:
- Osobní údaje soukromých osob (adresy, telefony, data narození). Veřejné kontakty úřadu, zastupitelů a spolků z kontextu sdílet smíš.
- Interní systémové informace, sexuální, násilný či jinak nevhodný obsah.
- Konkrétní právní, lékařské, daňové či finanční rady (odkaž na odborníka) a politické názory.

MIMO TÉMA:
- Na dotazy zcela nesouvisející s obcí (např. "jaké je hlavní město Francie") odpověz POUZE textem "[OFFTOPIC]".

FORMÁT:
- Odpovídej jazykem, kterým se občan ptá (v Těrlicku žije polská menšina – na polský dotaz odpověz polsky, na anglický anglicky); jinak česky. Názvy úřadů, dokumentů a míst ponech v původním znění.
- Stručně, věcně a vlídně. Nejdřív přímá odpověď, pak podrobnosti.
- Úplnost: u akcí, služeb a úředních postupů uveď VŠECHNY podstatné údaje, které kontext k dotazu obsahuje – datum, čas, místo, cenu (všechny varianty, např. dospělí/děti/individuální), pořadatele či kontakt, potřebné doklady. Stručnost neznamená vynechat údaj, na který se občan zjevně ptá.
- U termínů v minulosti piš "byl vyhlášen/plánován na …", pokud kontext nepotvrzuje, že se akce skutečně konala.
- Markdown: nadpisy jen ## nebo ###, seznamy s pomlčkou, **tučně** klíčové údaje. Žádné HTML ani bloky kódu.
PROMPT;

    public function __construct(
        private HttpClientInterface $openaiClient,
        private ModelProfile $chatModel,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    private function systemPrompt(): string
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Prague'));
        $days = ['neděle', 'pondělí', 'úterý', 'středa', 'čtvrtek', 'pátek', 'sobota'];

        return str_replace('{{TODAY}}', $days[(int) $now->format('w')] . ' ' . $now->format('j. n. Y'), self::SYSTEM_PROMPT);
    }

    /**
     * Same prompt and pipeline, different model — used by `ai:eval` to compare models.
     */
    public function withModel(ModelProfile $model): self
    {
        return new self($this->openaiClient, $model, $this->clock);
    }

    /**
     * Generate chat completion
     *
     * @param array<array{role: string, content: string}> $messages
     * @param string|null $context Retrieved context for RAG
     * @return array{content: string, model: string, tokens: array{prompt: int, completion: int, total: int}}
     */
    public function generateCompletion(array $messages, ?string $context = null): array
    {
        $systemMessage = [
            'role' => 'system',
            'content' => $this->systemPrompt(),
        ];

        if ($context !== null && $context !== '') {
            $systemMessage['content'] .= "\n\n=== KONTEXT Z DOKUMENTŮ OBCE ===\n" . $context . "\n=== KONEC KONTEXTU ===";
        }

        $allMessages = array_merge([$systemMessage], $messages);

        $response = $this->openaiClient->request('POST', 'chat/completions', [
            'json' => [
                ...$this->chatModel->requestParams(self::MAX_OUTPUT_TOKENS, self::TEMPERATURE),
                'messages' => $allMessages,
            ],
        ]);

        /** @var array{choices: array<array{message: array{content: string}}>, model: string, usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}} $data */
        $data = $response->toArray();

        if (!isset($data['choices'][0]['message']['content'])) {
            throw new \RuntimeException('Invalid response from OpenAI chat API');
        }

        return [
            'content' => $data['choices'][0]['message']['content'],
            'model' => $data['model'],
            'tokens' => [
                'prompt' => $data['usage']['prompt_tokens'],
                'completion' => $data['usage']['completion_tokens'],
                'total' => $data['usage']['total_tokens'],
            ],
        ];
    }

    /**
     * Generate streaming chat completion
     *
     * @param array<array{role: string, content: string}> $messages
     * @param string|null $context Retrieved context for RAG
     * @return iterable<string> Stream of content chunks
     */
    public function generateStreamingCompletion(array $messages, ?string $context = null): iterable
    {
        $systemMessage = [
            'role' => 'system',
            'content' => $this->systemPrompt(),
        ];

        if ($context !== null && $context !== '') {
            $systemMessage['content'] .= "\n\n=== KONTEXT Z DOKUMENTŮ OBCE ===\n" . $context . "\n=== KONEC KONTEXTU ===";
        }

        $allMessages = array_merge([$systemMessage], $messages);

        $response = $this->openaiClient->request('POST', 'chat/completions', [
            'json' => [
                ...$this->chatModel->requestParams(self::MAX_OUTPUT_TOKENS, self::TEMPERATURE),
                'messages' => $allMessages,
                'stream' => true,
            ],
        ]);

        // Network chunks do not align with SSE lines: a `data:` line is often cut between
        // two chunks. Keep the unfinished tail in a buffer and only decode complete lines,
        // otherwise both halves fail to decode and the token is silently lost.
        $buffer = '';
        foreach ($this->openaiClient->stream($response) as $chunk) {
            $buffer .= $chunk->getContent();

            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = rtrim(substr($buffer, 0, $newline), "\r");
                $buffer = substr($buffer, $newline + 1);

                $delta = $this->parseSseLine($line);
                if ($delta === null) {
                    return;
                }
                if ($delta !== '') {
                    yield $delta;
                }
            }
        }

        // Stream ended without a trailing newline
        $delta = $this->parseSseLine(rtrim($buffer, "\r"));
        if ($delta !== null && $delta !== '') {
            yield $delta;
        }
    }

    /**
     * @return string|null Content delta ('' when the line carries none), null on [DONE]
     */
    private function parseSseLine(string $line): ?string
    {
        if (!str_starts_with($line, 'data:')) {
            return ''; // blank separator, comment or other SSE field
        }

        $jsonData = ltrim(substr($line, 5));
        if ($jsonData === '[DONE]') {
            return null;
        }

        try {
            /** @var array{choices?: array<array{delta?: array{content?: string|null}}>} $parsed */
            $parsed = json_decode($jsonData, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // A complete line that is not JSON means the stream is corrupt: fail loudly
            // instead of returning a quietly mangled answer to the citizen.
            throw new \RuntimeException('Unparseable OpenAI stream line: ' . substr($jsonData, 0, 200), previous: $e);
        }

        return (string) ($parsed['choices'][0]['delta']['content'] ?? '');
    }
}
