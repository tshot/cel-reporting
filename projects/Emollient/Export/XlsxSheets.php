<?php

namespace CEL\Projects\Emollient\Export;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * XlsxSheets — writes a workbook from sheet definitions, in the same style as the
 * Weekly Meeting Excel download (row 1 = description, row 2 = headers, filter, frozen panes).
 *
 *   XlsxSheets::build(['Sheet name' => ['rows' => [[col => val], ...], 'meta' => '...', 'colour' => '1F3864']])
 *
 * Uses PhpSpreadsheet when installed, otherwise a plain XLSX written with ZipArchive.
 */
final class XlsxSheets
{
    public static function build(array $defs): string
    {
        if (class_exists('\\PhpOffice\\PhpSpreadsheet\\Spreadsheet')) {
            return self::withPhpSpreadsheet($defs);
        }
        $names = array_keys($defs);
        $xmls  = array_map(fn($n) => self::buildSheetXml($defs[$n]['rows'], $defs[$n]['meta']), $names);
        return self::packXlsx($names, $xmls);
    }

    private static function withPhpSpreadsheet(array $defs): string
    {
        $sp = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sp->removeSheetByIndex(0);

        $sheets    = array_map(fn($d) => $d['rows'],   $defs);
        $sheetMeta = array_map(fn($d) => $d['meta'],   $defs);
        $colours   = array_map(fn($d) => $d['colour'], $defs);

        foreach ($sheets as $sheetName => $rows) {
            $ws = new \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet($sp, $sheetName);
            $sp->addSheet($ws);

            $hdrColour = $colours[$sheetName] ?? '1F3864';

            // Row 1 — meta info
            $ws->setCellValue('A1', $sheetMeta[$sheetName]);
            $ws->mergeCells('A1:Z1');
            $ws->getStyle('A1')->applyFromArray([
                'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'name' => 'Arial', 'size' => 10],
                'fill'      => ['fillType' => 'solid', 'startColor' => ['rgb' => $hdrColour]],
                'alignment' => ['horizontal' => 'left', 'vertical' => 'center'],
            ]);
            $ws->getRowDimension(1)->setRowHeight(20);

            if (empty($rows)) {
                $ws->setCellValue('A2', 'No data for this period.');
                continue;
            }

            // Row 2 — column headers
            $headers = array_keys($rows[0]);
            $col = 1;
            foreach ($headers as $h) {
                $ws->setCellValue(Coordinate::stringFromColumnIndex($col) . 2, $h);
                $ws->getStyle(Coordinate::stringFromColumnIndex($col) . 2)->applyFromArray([
                    'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'name' => 'Arial', 'size' => 9],
                    'fill'      => ['fillType' => 'solid', 'startColor' => ['rgb' => $hdrColour]],
                    'alignment' => ['horizontal' => 'center', 'vertical' => 'center'],
                ]);
                $ws->getColumnDimension(Coordinate::stringFromColumnIndex($col))->setAutoSize(true);
                $col++;
            }
            $ws->getRowDimension(2)->setRowHeight(18);

            // Data rows — values cell by cell, styles applied per range
            // (per-cell styling is very slow on the larger sepsis / emolliation sheets)
            $lastCol = Coordinate::stringFromColumnIndex(count($headers));
            foreach ($rows as $i => $row) {
                $excelRow = $i + 3;
                $col = 1;
                foreach ($headers as $h) {
                    $v = $row[$h] ?? '';
                    if (is_string($v)) $v = self::clean($v);
                    if (is_string($v) && $v !== '' && ($v[0] === '=' || !is_numeric($v))) {
                        $ws->setCellValueExplicit(Coordinate::stringFromColumnIndex($col) . $excelRow, $v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    } else {
                        $ws->setCellValue(Coordinate::stringFromColumnIndex($col) . $excelRow, $v);
                    }
                    $col++;
                }
                if ($i % 2 === 1) {
                    $ws->getStyle("A{$excelRow}:{$lastCol}{$excelRow}")->applyFromArray([
                        'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'F5F8FC']],
                    ]);
                }
            }
            $lastRow = count($rows) + 2;
            $ws->getStyle("A3:{$lastCol}{$lastRow}")->applyFromArray([
                'font'      => ['name' => 'Arial', 'size' => 9],
                'alignment' => ['horizontal' => 'left', 'vertical' => 'center'],
                'borders'   => ['bottom' => ['borderStyle' => 'thin', 'color' => ['rgb' => 'E0E0E0']]],
            ]);
            $ws->getDefaultRowDimension()->setRowHeight(16);

            $ws->freezePane('A3');
            $ws->setAutoFilter("A2:{$lastCol}2");
        }

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($sp);
        ob_start();
        $writer->save('php://output');
        return ob_get_clean();
    }

    private static function buildSheetXml(array $rows, string $meta): string
    {
        $xml  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $xml .= '<sheetData>';
        $xml .= '<row r="1"><c r="A1" t="inlineStr"><is><t>' . self::xe($meta) . '</t></is></c></row>';

        if (empty($rows)) {
            $xml .= '<row r="2"><c r="A2" t="inlineStr"><is><t>No data for this period.</t></is></c></row>';
            $xml .= '</sheetData></worksheet>';
            return $xml;
        }

        $headers = array_keys($rows[0]);
        $xml .= '<row r="2">';
        foreach ($headers as $ci => $h) {
            $col = self::colName($ci);
            $xml .= "<c r=\"{$col}2\" t=\"inlineStr\"><is><t>" . self::xe($h) . '</t></is></c>';
        }
        $xml .= '</row>';

        foreach ($rows as $ri => $row) {
            $excelRow = $ri + 3;
            $xml .= "<row r=\"{$excelRow}\">";
            foreach ($headers as $ci => $h) {
                $col = self::colName($ci);
                $val = $row[$h] ?? '';
                $xml .= "<c r=\"{$col}{$excelRow}\" t=\"inlineStr\"><is><t>" . self::xe((string)$val) . '</t></is></c>';
            }
            $xml .= '</row>';
        }

        $xml .= '</sheetData></worksheet>';
        return $xml;
    }

    private static function packXlsx(array $sheetNames, array $sheetXmls): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'wm_xlsx_');
        $zip = new \ZipArchive();
        $zip->open($tmpFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        $ct  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $ct .= '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
        $ct .= '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
        $ct .= '<Default Extension="xml"  ContentType="application/xml"/>';
        $ct .= '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        foreach ($sheetNames as $i => $name) {
            $n   = $i + 1;
            $ct .= "<Override PartName=\"/xl/worksheets/sheet{$n}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        }
        $ct .= '</Types>';
        $zip->addFromString('[Content_Types].xml', $ct);

        $rels  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $rels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $rels .= '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>';
        $rels .= '</Relationships>';
        $zip->addFromString('_rels/.rels', $rels);

        $wb  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $wb .= '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        $wb .= '<sheets>';
        foreach ($sheetNames as $i => $name) {
            $n   = $i + 1;
            $wb .= "<sheet name=\"" . self::xe($name) . "\" sheetId=\"{$n}\" r:id=\"rId{$n}\"/>";
        }
        $wb .= '</sheets></workbook>';
        $zip->addFromString('xl/workbook.xml', $wb);

        $wbRels  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $wbRels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($sheetNames as $i => $name) {
            $n       = $i + 1;
            $wbRels .= "<Relationship Id=\"rId{$n}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$n}.xml\"/>";
        }
        $wbRels .= '</Relationships>';
        $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);

        foreach ($sheetXmls as $i => $sheetXml) {
            $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $sheetXml);
        }

        $zip->close();
        $content = file_get_contents($tmpFile);
        unlink($tmpFile);
        return $content;
    }

    private static function xe(string $s): string
    {
        return htmlspecialchars(self::clean($s), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Drops control characters that are not allowed in XLSX XML (free text can contain them). */
    private static function clean(string $s): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
    }

    private static function colName(int $zeroIdx): string
    {
        $n   = $zeroIdx + 1;
        $col = '';
        while ($n > 0) {
            $rem  = ($n - 1) % 26;
            $col  = chr(65 + $rem) . $col;
            $n    = (int)(($n - 1) / 26);
        }
        return $col;
    }
}
