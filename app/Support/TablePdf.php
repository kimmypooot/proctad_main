<?php

namespace App\Support;

use setasign\Fpdi\Fpdi;

/**
 * A plain landscape table as PDF. FPDF rather than dompdf: the member list
 * runs to thousands of rows, which an HTML renderer cannot hold in memory.
 */
class TablePdf
{
    private const WIDTH = 277.0;

    /**
     * @param  list<string>  $headings
     * @param  iterable<list<mixed>>  $rows
     */
    public static function render(string $title, array $headings, iterable $rows): string
    {
        $rows = collect($rows)->map(fn (array $row) => array_map(fn ($value) => self::text($value), $row));
        $headings = array_map(fn ($value) => self::text($value), $headings);

        // Columns share the page by their longest content, within limits.
        $weights = collect($headings)->map(fn (string $heading, int $i) => min(40, max(8, strlen($heading), (int) $rows->max(fn (array $row) => strlen($row[$i])))));
        $widths = $weights->map(fn (int $weight) => self::WIDTH * $weight / $weights->sum())->all();

        $pdf = new Fpdi('L', 'mm', 'A4');
        $pdf->SetMargins(10, 10);
        $pdf->SetAutoPageBreak(false);

        $line = function (array $cells, string $style) use ($pdf, $widths) {
            $pdf->SetFont('Helvetica', $style, 7);
            foreach ($cells as $i => $text) {
                while ($text !== '' && $pdf->GetStringWidth($text) > $widths[$i] - 2) {
                    $text = substr($text, 0, -1);
                }
                $pdf->Cell($widths[$i], 5, $text, 1);
            }
            $pdf->Ln();
        };
        $newPage = function () use ($pdf, $title, $headings, $line) {
            $pdf->AddPage();
            $pdf->SetFont('Helvetica', 'B', 11);
            $pdf->Cell(0, 6, self::text($title.' - '.now()->format('F j, Y')), 0, 1);
            $line($headings, 'B');
        };

        $newPage();
        foreach ($rows as $row) {
            if ($pdf->GetY() > 193) {
                $newPage();
            }
            $line($row, '');
        }

        return $pdf->Output('S');
    }

    private static function text(mixed $value): string
    {
        // Undo the spreadsheet formula guard, which has no meaning on paper.
        $value = preg_replace('/^\'(?=[=+\-@])/', '', (string) $value);

        return mb_convert_encoding(strtr($value, ["\u{2013}" => '-', "\u{2014}" => '-', "\u{2019}" => "'"]), 'ISO-8859-1', 'UTF-8');
    }
}
