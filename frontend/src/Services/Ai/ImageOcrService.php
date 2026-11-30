<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use Symfony\Contracts\HttpClient\HttpClientInterface;

readonly final class ImageOcrService
{
    public function __construct(
        private HttpClientInterface $openaiClient,
        private ModelProfile $visionModel,
    ) {
    }

    private const MAX_RETRIES = 3;
    private const INITIAL_DELAY_MS = 2000; // 2 seconds

    /**
     * Extract text from an image (public URL, OpenAI downloads it).
     *
     * @return array{text: string, model: string, tokens: int}
     */
    public function extractText(string $imageUrl): array
    {
        return $this->complete([
            [
                'type' => 'text',
                'text' => 'Extract all readable text from this image (posters, notices, documents). Return ONLY the text exactly as it appears, preserving line breaks, as plain text without code fences, quotes or commentary. If the image contains no meaningful text (photo, logo, decoration), return nothing at all.',
            ],
            ['type' => 'image_url', 'image_url' => ['url' => $imageUrl]],
        ], 4096);
    }

    /**
     * Extract text from a scanned (image-only) PDF: the PDF is sent inline, OpenAI renders its pages.
     *
     * @return array{text: string, model: string, tokens: int}
     */
    public function extractTextFromPdf(string $pdfBytes, string $filename): array
    {
        return $this->complete([
            [
                'type' => 'text',
                'text' => 'This is a scanned document of the municipality Těrlicko. Transcribe all readable text in reading order. Return ONLY the text, plain text with line breaks and simple "- " lists, without code fences or commentary. Skip page numbers and repeated headers. If there is no meaningful text, return nothing at all.',
            ],
            [
                'type' => 'file',
                'file' => [
                    'filename' => $filename,
                    'file_data' => 'data:application/pdf;base64,' . base64_encode($pdfBytes),
                ],
            ],
        ], self::PDF_MAX_OUTPUT_TOKENS);
    }

    /** Output cap for a whole scanned PDF (~40 pages of dense Czech text). */
    private const int PDF_MAX_OUTPUT_TOKENS = 32000;

    /**
     * @param list<array<string, mixed>> $content
     * @return array{text: string, model: string, tokens: int}
     */
    private function complete(array $content, int $maxOutputTokens): array
    {
        $lastException = null;

        for ($attempt = 0; $attempt < self::MAX_RETRIES; $attempt++) {
            try {
                $response = $this->openaiClient->request('POST', 'chat/completions', [
                    'json' => [
                        ...$this->visionModel->requestParams($maxOutputTokens, 0.0),
                        'messages' => [['role' => 'user', 'content' => $content]],
                    ],
                    'timeout' => 300,
                ]);

                /** @var array{choices: array<array{message: array{content: string|null}}>, model: string, usage: array{total_tokens: int}} $data */
                $data = $response->toArray();

                if (!array_key_exists('content', $data['choices'][0]['message'] ?? [])) {
                    throw new \RuntimeException('Invalid response from OpenAI Vision API');
                }

                return [
                    'text' => self::cleanOcrText(TextSanitizer::sanitizeUtf8((string) $data['choices'][0]['message']['content'])),
                    'model' => $data['model'],
                    'tokens' => $data['usage']['total_tokens'],
                ];
            } catch (\Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface $e) {
                $lastException = $e;
                $statusCode = $e->getResponse()->getStatusCode();

                // Retry on rate limit (429) or server errors (5xx)
                if ($statusCode === 429 || $statusCode >= 500) {
                    usleep(self::INITIAL_DELAY_MS * (2 ** $attempt) * 1000);
                    continue;
                }

                throw $e;
            }
        }

        throw $lastException ?? new \RuntimeException('Failed to extract text after retries');
    }

    /** Fewer letters than this is a photo caption fragment ("3", "10:89"), not searchable content. */
    private const int MIN_LETTERS = 8;

    /**
     * Strip code fences the model likes to wrap output in, and treat near-empty output as "no text"
     * so photos do not end up in the index as noise chunks.
     */
    public static function cleanOcrText(string $text): string
    {
        $text = trim(preg_replace('/^\s*```[a-z]*\s*$/mi', '', $text) ?? $text);

        if (preg_match_all('/\p{L}/u', $text) < self::MIN_LETTERS) {
            return '';
        }

        return $text;
    }
}
