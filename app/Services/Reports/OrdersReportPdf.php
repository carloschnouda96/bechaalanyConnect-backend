<?php

namespace App\Services\Reports;

use Mpdf\Mpdf;

/**
 * Renders the shared report HTML through mPDF (pure PHP, shapes Arabic). The same Blade partial
 * feeds the print view, so the two cannot drift. Streamed to the caller, never stored.
 */
class OrdersReportPdf
{
    public static function render(string $html, string $footerLeft): string
    {
        $tmp = storage_path('app/mpdf-tmp');
        if (!is_dir($tmp)) {
            @mkdir($tmp, 0775, true);
        }

        @ini_set('memory_limit', '512M');
        @set_time_limit(120);
        // mPDF refuses an HTML string over pcre.backtrack_limit (1M by default); a 2,000-row table is ~1.3M.
        @ini_set('pcre.backtrack_limit', '20000000');

        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'tempDir' => $tmp,
            'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 12, 'margin_bottom' => 16,
            'default_font' => 'dejavusans',
            'default_font_size' => 8,
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);
        $pdf->SetTitle('Sales report');
        $pdf->SetHTMLFooter(
            '<table width="100%" style="font-size:7pt;color:#555"><tr>'
            . '<td>' . e($footerLeft) . '</td>'
            . '<td align="right">Page {PAGENO} of {nbpg}</td></tr></table>'
        );
        $pdf->WriteHTML($html);

        return $pdf->Output('', 'S');
    }
}
