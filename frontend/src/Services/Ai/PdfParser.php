<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use Smalot\PdfParser\Parser as SmalotPdfParser;
use Symfony\Component\Process\Process;

readonly final class PdfParser
{
    /** Per-PDF memory cap for the child process; the web container's whole cgroup is 1.5 GB. */
    private const string CHILD_MEMORY_LIMIT = '768M';
    private const int CHILD_TIMEOUT_SECONDS = 180;

    public function __construct(
        private SmalotPdfParser $parser,
        private string $projectDir,
    ) {
    }

    /**
     * Parse in a child process (`ai:extract-pdf`). smalot/pdfparser can take well over 1 GB on
     * some PDFs; in-process that got the whole ingest OOM-killed. Isolated, one bad PDF fails
     * alone (RuntimeException -> recorded as failed) and its memory is returned to the OS.
     */
    public function extractTextIsolated(string $url): string
    {
        $process = new Process(
            [\PHP_BINARY, '-d', 'memory_limit=' . self::CHILD_MEMORY_LIMIT, 'bin/console', 'ai:extract-pdf', $url, '--no-debug'],
            $this->projectDir,
            timeout: self::CHILD_TIMEOUT_SECONDS,
        );
        $process->run();

        if (!$process->isSuccessful()) {
            throw new \RuntimeException(sprintf(
                'PDF extraction failed (exit %s): %s',
                var_export($process->getExitCode(), true),
                mb_substr(trim($process->getErrorOutput() . ' ' . $process->getOutput()), 0, 300),
            ));
        }

        return $process->getOutput();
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
     * Whether extracted text is readable prose rather than labels of a drawing/map/plan
     * (e.g. zoning-plan sheets yield thousands of "LU", "MU.z" lines). Such text is pure
     * noise for retrieval. Conservative: tables inside regulations still pass, because
     * those documents also contain sentence-like lines.
     */
    public function looksLikeProse(string $text): bool
    {
        $lines = array_filter(array_map('trim', explode("\n", $text)), static fn (string $line): bool => $line !== '');
        if (count($lines) < 40) {
            return true; // too little text to judge, keep it
        }

        $total = 0;
        $prose = 0;
        foreach ($lines as $line) {
            $length = mb_strlen($line);
            $total += $length;
            if (preg_match_all('/\p{L}{2,}/u', $line) >= 5) {
                $prose += $length;
            }
        }

        return $prose / $total >= 0.2;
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
