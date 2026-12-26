<?php

namespace App\Support\Reports;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — PdfReportExporter
//  Location: app/Support/Reports/PdfReportExporter.php
//
//  Renders the same "report document" array ExcelReportExporter
//  consumes (see that class's doc comment for the shape) through
//  resources/views/reports/pdf.blade.php and streams it back as a
//  downloadable, colored PDF.
//
//  PDF ENGINE — mPDF (audit finding M3).
//  The previous engine (dompdf) cannot join Arabic letters into
//  their connected forms, and does not lay text out right-to-left,
//  so every Arabic PDF came out as disconnected letters in the wrong
//  order — unreadable. mPDF does both natively: it shapes Arabic
//  script and runs the bidirectional algorithm, so Arabic, English
//  and numbers can sit in the same line and read correctly. It ships
//  its own fonts with Arabic letters (DejaVu Sans / XB Riyaz), so no
//  font has to be installed or registered by hand.
//
//  Requires composer package mpdf/mpdf — see docs/EXPORT_SETUP.md.
//  Until that is installed on a server, this falls back to dompdf
//  (if present) so English exports keep working, and logs a warning
//  that Arabic PDFs need mPDF.
// ══════════════════════════════════════════════════════════════════
class PdfReportExporter
{
    /** Characters of HTML given to mPDF at a time. */
    private const CHUNK = 200000;

    /** mPDF holds a whole table in memory: about 300 MB for 3,000 rows. */
    private const MEMORY = '512M';

    private const SECONDS = 120;

    public static function stream(array $doc, string $filename): Response
    {
        $html = View::make('reports.pdf', ['doc' => $doc])->render();

        $output = class_exists(\Mpdf\Mpdf::class)
            ? self::renderWithMpdf($html, (bool) ($doc['rtl'] ?? false))
            : self::renderWithDompdf($html);

        return response($output, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
            'Cache-Control'       => 'max-age=0',
        ]);
    }

    /**
     * The PDF as a string, rendered by mPDF with Arabic shaping and
     * right-to-left layout switched on.
     */
    public static function renderWithMpdf(string $html, bool $rtl): string
    {
        self::raiseLimits();

        $tempDir = storage_path('framework/cache/mpdf');

        if (! is_dir($tempDir)) {
            @mkdir($tempDir, 0775, true);
        }

        $mpdf = new \Mpdf\Mpdf([
            'mode'              => 'utf-8',
            'format'            => 'A4',
            'orientation'       => 'P',
            'margin_left'       => 10,
            'margin_right'      => 10,
            'margin_top'        => 9,
            'margin_bottom'     => 12,
            'default_font'      => 'dejavusans',
            'tempDir'           => $tempDir,
            // Pick a font that has the letters for each language, and
            // shape Arabic into its joined forms.
            'autoScriptToLang'  => true,
            'autoLangToFont'    => true,
            'useSubstitutions'  => true,
        ]);

        $mpdf->SetDirectionality($rtl ? 'rtl' : 'ltr');
        // Report files never load anything from the internet.
        $mpdf->showImageErrors = false;

        $chunks = self::chunks($html);
        $last   = count($chunks) - 1;

        foreach ($chunks as $i => $chunk) {
            $mpdf->WriteHTML(
                $chunk,
                $i === 0 ? \Mpdf\HTMLParserMode::DEFAULT_MODE : \Mpdf\HTMLParserMode::HTML_BODY,
                $i === 0,
                $i === $last,
            );
        }

        return $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }

    /** For this request only, and never below what the server already gives. */
    private static function raiseLimits(): void
    {
        $memory = ini_parse_quantity((string) ini_get('memory_limit'));

        if ($memory > 0 && $memory < ini_parse_quantity(self::MEMORY)) {
            ini_set('memory_limit', self::MEMORY);
        }

        $seconds = (int) ini_get('max_execution_time');

        if ($seconds > 0 && $seconds < self::SECONDS) {
            set_time_limit(self::SECONDS);
        }
    }

    /**
     * mPDF refuses a piece of HTML longer than pcre.backtrack_limit, which
     * a report with a few thousand rows passes. It is cut after a table row.
     *
     * @return list<string>
     */
    private static function chunks(string $html): array
    {
        $size   = min(self::CHUNK, intdiv((int) ini_get('pcre.backtrack_limit'), 2));
        $chunks = [''];

        foreach (preg_split('#(?<=</tr>)#', $html) as $piece) {
            if ($chunks[array_key_last($chunks)] !== '' && strlen($chunks[array_key_last($chunks)]) + strlen($piece) > $size) {
                $chunks[] = '';
            }

            $chunks[array_key_last($chunks)] .= $piece;
        }

        return $chunks;
    }

    /**
     * Fallback only — used while mpdf/mpdf is not yet installed.
     * English is fine; Arabic will not join correctly.
     */
    private static function renderWithDompdf(string $html): string
    {
        Log::warning('PDF export: mpdf/mpdf is not installed, falling back to dompdf. Arabic PDFs will not display correctly. See docs/EXPORT_SETUP.md.');

        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->setPaper('a4', 'portrait');
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return $dompdf->output();
    }
}
