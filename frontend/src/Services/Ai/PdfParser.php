<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use Smalot\PdfParser\Parser as SmalotPdfParser;

readonly final class PdfParser
{
    public function __construct(
        private SmalotPdfParser $parser,
    ) {
    }

    /**
     * Extract text from PDF file or URL
     *
     * @return array{text: string, pages: int, metadata: array<string, mixed>}
     */
    public function extractText(string $filePathOrUrl): array
    {
        try {
            $pdf = $this->parser->parseFile($filePathOrUrl);
            $text = $pdf->getText();
            $pages = count($pdf->getPages());

            $details = $pdf->getDetails();

            return [
                'text' => $text,
                'pages' => $pages,
                'metadata' => [
                    'title' => $details['Title'] ?? null,
                    'author' => $details['Author'] ?? null,
                    'subject' => $details['Subject'] ?? null,
                    'keywords' => $details['Keywords'] ?? null,
                    'creator' => $details['Creator'] ?? null,
                    'producer' => $details['Producer'] ?? null,
                    'creation_date' => $details['CreationDate'] ?? null,
                    'mod_date' => $details['ModDate'] ?? null,
                ],
            ];
        } catch (\Exception $e) {
            throw new \RuntimeException(
                sprintf('Failed to parse PDF: %s', $e->getMessage()),
                0,
                $e
            );
        }
    }

    /**
     * Clean and normalize PDF text, keeping line and paragraph breaks
     * (the chunker uses them to split at headings like "Čl. 3" or "§ 5").
     */
    public function cleanText(string $text): string
    {
        // Sanitize to valid UTF-8 first
        $text = TextSanitizer::sanitizeUtf8($text);

        // Normalize line breaks (form feed = page break)
        $text = str_replace(["\r\n", "\r", "\f"], "\n", $text);

        // Collapse horizontal whitespace (tabs, non-breaking spaces) but keep newlines
        $text = preg_replace('/[^\S\n]+/u', ' ', $text) ?? $text;

        // Remove non-printable characters except newlines
        $text = preg_replace('/[^\P{C}\n]+/u', '', $text) ?? $text;

        // Trim each line
        $text = preg_replace('/^ +| +$/m', '', $text) ?? $text;

        // At most one empty line between paragraphs
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }
}
