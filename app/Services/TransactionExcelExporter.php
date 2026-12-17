<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;
use ZipArchive;

class TransactionExcelExporter
{
    /**
     * Style indices matching buildStylesXml().
     */
    private const STYLE_DEFAULT = 0;

    private const STYLE_TITLE = 1;

    private const STYLE_SECTION_USER = 2;

    private const STYLE_SECTION_PARTNER = 3;

    private const STYLE_TABLE_HEADER = 4;

    private const STYLE_CELL_TEXT = 5;

    private const STYLE_CELL_CENTER = 6;

    private const STYLE_CURRENCY_INCOME = 7;

    private const STYLE_CURRENCY_EXPENSE = 8;

    private const STYLE_SUMMARY_LABEL = 9;

    private const STYLE_SUMMARY_INCOME = 10;

    private const STYLE_SUMMARY_EXPENSE = 11;

    private const STYLE_SUMMARY_NET = 12;

    /**
     * Generate a temporary .xlsx file grouped by month with side-by-side couple data.
     *
     * @param  Collection<int, Transaction>  $userTransactions
     * @param  Collection<int, Transaction>  $partnerTransactions
     */
    public function generate(
        User $user,
        Collection $userTransactions,
        ?User $partner = null,
        ?Collection $partnerTransactions = null,
    ): string {
        $partnerTransactions ??= collect();
        $hasCouple = $partner !== null;

        $groupedUser = $userTransactions->groupBy(
            fn (Transaction $tx): string => Carbon::parse($tx->transaction_date)->format('Y-m')
        );

        $groupedPartner = $hasCouple
            ? $partnerTransactions->groupBy(
                fn (Transaction $tx): string => Carbon::parse($tx->transaction_date)->format('Y-m')
            )
            : collect();

        $monthKeys = $groupedUser->keys()
            ->merge($groupedPartner->keys())
            ->unique()
            ->sortDesc()
            ->values();

        $sheets = [];
        if ($monthKeys->isEmpty()) {
            $sheets[] = [
                'name' => 'Transaksi',
                'xml' => $this->buildMonthSheetXml(
                    monthTitle: 'Laporan Transaksi',
                    user: $user,
                    userRows: collect(),
                    partner: $partner,
                    partnerRows: collect(),
                ),
            ];
        } else {
            $usedNames = [];
            foreach ($monthKeys as $monthKey) {
                $carbonMonth = Carbon::createFromFormat('Y-m', $monthKey)->startOfMonth();
                $monthLabel = $carbonMonth->translatedFormat('F Y');
                $sheetName = $this->uniqueSheetName($monthLabel, $usedNames);
                $usedNames[] = $sheetName;

                $sheets[] = [
                    'name' => $sheetName,
                    'xml' => $this->buildMonthSheetXml(
                        monthTitle: 'Laporan Transaksi — '.$monthLabel,
                        user: $user,
                        userRows: $groupedUser->get($monthKey, collect())->values(),
                        partner: $partner,
                        partnerRows: $groupedPartner->get($monthKey, collect())->values(),
                    ),
                ];
            }
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'catat_duit_xlsx_');
        if ($tempPath === false) {
            throw new RuntimeException('Gagal membuat file sementara untuk export Excel.');
        }

        $xlsxPath = $tempPath.'.xlsx';
        @unlink($tempPath);

        $zip = new ZipArchive;
        if ($zip->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Gagal membuat arsip Excel (.xlsx).');
        }

        $zip->addFromString('[Content_Types].xml', $this->buildContentTypesXml(count($sheets)));
        $zip->addFromString('_rels/.rels', $this->buildRootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->buildWorkbookXml($sheets));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->buildWorkbookRelsXml(count($sheets)));
        $zip->addFromString('xl/styles.xml', $this->buildStylesXml());

        foreach ($sheets as $index => $sheet) {
            $sheetNumber = $index + 1;
            $zip->addFromString("xl/worksheets/sheet{$sheetNumber}.xml", $sheet['xml']);
        }

        $zip->close();

        return $xlsxPath;
    }

    /**
     * Build a single monthly worksheet XML with User data on the left (A-E) and Couple data on the right (G-K).
     *
     * @param  Collection<int, Transaction>  $userRows
     * @param  Collection<int, Transaction>  $partnerRows
     */
    private function buildMonthSheetXml(
        string $monthTitle,
        User $user,
        Collection $userRows,
        ?User $partner,
        Collection $partnerRows,
    ): string {
        $hasCouple = $partner !== null;
        $lastCol = $hasCouple ? 'K' : 'E';

        $rowsXml = [];
        $mergeCells = [];

        // Row 1: Main Title
        $rowsXml[] = $this->buildRowXml(1, [
            $this->inlineStringCell('A1', strtoupper($monthTitle), self::STYLE_TITLE),
        ], 26);
        $mergeCells[] = "A1:{$lastCol}1";

        // Row 3: Side-by-side Section Headers
        $sectionCells = [
            $this->inlineStringCell('A3', 'DATA SAYA — '.$user->name, self::STYLE_SECTION_USER),
        ];
        $mergeCells[] = 'A3:E3';

        if ($hasCouple) {
            $sectionCells[] = $this->inlineStringCell('G3', 'DATA COUPLE — '.$partner->name, self::STYLE_SECTION_PARTNER);
            $mergeCells[] = 'G3:K3';
        }
        $rowsXml[] = $this->buildRowXml(3, $sectionCells, 22);

        // Row 4: Table Column Headers
        $headerCells = [
            $this->inlineStringCell('A4', 'Tanggal', self::STYLE_TABLE_HEADER),
            $this->inlineStringCell('B4', 'Kategori', self::STYLE_TABLE_HEADER),
            $this->inlineStringCell('C4', 'Keterangan', self::STYLE_TABLE_HEADER),
            $this->inlineStringCell('D4', 'Tipe', self::STYLE_TABLE_HEADER),
            $this->inlineStringCell('E4', 'Nominal', self::STYLE_TABLE_HEADER),
        ];

        if ($hasCouple) {
            $headerCells[] = $this->inlineStringCell('G4', 'Tanggal', self::STYLE_TABLE_HEADER);
            $headerCells[] = $this->inlineStringCell('H4', 'Kategori', self::STYLE_TABLE_HEADER);
            $headerCells[] = $this->inlineStringCell('I4', 'Keterangan', self::STYLE_TABLE_HEADER);
            $headerCells[] = $this->inlineStringCell('J4', 'Tipe', self::STYLE_TABLE_HEADER);
            $headerCells[] = $this->inlineStringCell('K4', 'Nominal', self::STYLE_TABLE_HEADER);
        }
        $rowsXml[] = $this->buildRowXml(4, $headerCells, 20);

        // Data rows starting at Row 5
        $maxDataRows = max($userRows->count(), $hasCouple ? $partnerRows->count() : 0);

        if ($maxDataRows === 0) {
            $emptyCells = [
                $this->inlineStringCell('A5', 'Tidak ada transaksi pada bulan ini.', self::STYLE_CELL_TEXT),
            ];
            $mergeCells[] = 'A5:E5';

            if ($hasCouple) {
                $emptyCells[] = $this->inlineStringCell('G5', 'Tidak ada transaksi pada bulan ini.', self::STYLE_CELL_TEXT);
                $mergeCells[] = 'G5:K5';
            }

            $rowsXml[] = $this->buildRowXml(5, $emptyCells, 19);
            $nextRow = 7;
        } else {
            for ($i = 0; $i < $maxDataRows; $i++) {
                $rowNum = 5 + $i;
                $cells = [];

                /** @var Transaction|null $uTx */
                $uTx = $userRows->get($i);
                if ($uTx !== null) {
                    $cells = array_merge($cells, $this->buildTransactionRowCells($uTx, $rowNum, ['A', 'B', 'C', 'D', 'E']));
                }

                if ($hasCouple) {
                    /** @var Transaction|null $pTx */
                    $pTx = $partnerRows->get($i);
                    if ($pTx !== null) {
                        $cells = array_merge($cells, $this->buildTransactionRowCells($pTx, $rowNum, ['G', 'H', 'I', 'J', 'K']));
                    }
                }

                $rowsXml[] = $this->buildRowXml($rowNum, $cells, 19);
            }

            $nextRow = 5 + $maxDataRows + 1;
        }

        // Summary Block (Total Pemasukan, Total Pengeluaran, Saldo Bersih)
        $userIncome = (float) $userRows->where('type', 'income')->sum('amount');
        $userExpense = (float) $userRows->where('type', 'expense')->sum('amount');
        $userNet = $userIncome - $userExpense;

        $partnerIncome = $hasCouple ? (float) $partnerRows->where('type', 'income')->sum('amount') : 0.0;
        $partnerExpense = $hasCouple ? (float) $partnerRows->where('type', 'expense')->sum('amount') : 0.0;
        $partnerNet = $partnerIncome - $partnerExpense;

        // Summary Row 1: Pemasukan
        $sumRow1 = [
            $this->inlineStringCell("D{$nextRow}", 'Total Pemasukan', self::STYLE_SUMMARY_LABEL),
            $this->numericCell("E{$nextRow}", $userIncome, self::STYLE_SUMMARY_INCOME),
        ];
        if ($hasCouple) {
            $sumRow1[] = $this->inlineStringCell("J{$nextRow}", 'Total Pemasukan', self::STYLE_SUMMARY_LABEL);
            $sumRow1[] = $this->numericCell("K{$nextRow}", $partnerIncome, self::STYLE_SUMMARY_INCOME);
        }
        $rowsXml[] = $this->buildRowXml($nextRow, $sumRow1, 20);

        // Summary Row 2: Pengeluaran
        $nextRow++;
        $sumRow2 = [
            $this->inlineStringCell("D{$nextRow}", 'Total Pengeluaran', self::STYLE_SUMMARY_LABEL),
            $this->numericCell("E{$nextRow}", $userExpense, self::STYLE_SUMMARY_EXPENSE),
        ];
        if ($hasCouple) {
            $sumRow2[] = $this->inlineStringCell("J{$nextRow}", 'Total Pengeluaran', self::STYLE_SUMMARY_LABEL);
            $sumRow2[] = $this->numericCell("K{$nextRow}", $partnerExpense, self::STYLE_SUMMARY_EXPENSE);
        }
        $rowsXml[] = $this->buildRowXml($nextRow, $sumRow2, 20);

        // Summary Row 3: Saldo Bersih
        $nextRow++;
        $sumRow3 = [
            $this->inlineStringCell("D{$nextRow}", 'Saldo Bersih', self::STYLE_SUMMARY_LABEL),
            $this->numericCell("E{$nextRow}", $userNet, self::STYLE_SUMMARY_NET),
        ];
        if ($hasCouple) {
            $sumRow3[] = $this->inlineStringCell("J{$nextRow}", 'Saldo Bersih', self::STYLE_SUMMARY_LABEL);
            $sumRow3[] = $this->numericCell("K{$nextRow}", $partnerNet, self::STYLE_SUMMARY_NET);
        }
        $rowsXml[] = $this->buildRowXml($nextRow, $sumRow3, 21);

        $colsXml = '<cols>'
            .'<col min="1" max="1" width="14" customWidth="1"/>'
            .'<col min="2" max="2" width="20" customWidth="1"/>'
            .'<col min="3" max="3" width="28" customWidth="1"/>'
            .'<col min="4" max="4" width="16" customWidth="1"/>'
            .'<col min="5" max="5" width="18" customWidth="1"/>';

        if ($hasCouple) {
            $colsXml .= '<col min="6" max="6" width="4" customWidth="1"/>'
                .'<col min="7" max="7" width="14" customWidth="1"/>'
                .'<col min="8" max="8" width="20" customWidth="1"/>'
                .'<col min="9" max="9" width="28" customWidth="1"/>'
                .'<col min="10" max="10" width="16" customWidth="1"/>'
                .'<col min="11" max="11" width="18" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $mergeXml = '';
        if ($mergeCells !== []) {
            $mergeTags = array_map(
                fn (string $ref): string => '<mergeCell ref="'.$ref.'"/>',
                $mergeCells
            );
            $mergeXml = '<mergeCells count="'.count($mergeCells).'">'.implode('', $mergeTags).'</mergeCells>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .$colsXml
            .'<sheetData>'.implode('', $rowsXml).'</sheetData>'
            .$mergeXml
            .'</worksheet>';
    }

    /**
     * Build 5 cells (Date, Category, Description, Type, Amount) for a transaction row.
     *
     * @param  array{0: string, 1: string, 2: string, 3: string, 4: string}  $cols
     * @return array<int, string>
     */
    private function buildTransactionRowCells(Transaction $tx, int $rowNum, array $cols): array
    {
        $dateStr = Carbon::parse($tx->transaction_date)->format('d/m/Y');
        $categoryName = $tx->category?->name ?? 'Lainnya';
        $description = $tx->description ?: '-';
        $typeLabel = $tx->type === 'income' ? 'Pemasukan' : 'Pengeluaran';
        $amountStyle = $tx->type === 'income' ? self::STYLE_CURRENCY_INCOME : self::STYLE_CURRENCY_EXPENSE;

        return [
            $this->inlineStringCell($cols[0].$rowNum, $dateStr, self::STYLE_CELL_CENTER),
            $this->inlineStringCell($cols[1].$rowNum, $categoryName, self::STYLE_CELL_TEXT),
            $this->inlineStringCell($cols[2].$rowNum, $description, self::STYLE_CELL_TEXT),
            $this->inlineStringCell($cols[3].$rowNum, $typeLabel, self::STYLE_CELL_CENTER),
            $this->numericCell($cols[4].$rowNum, (float) $tx->amount, $amountStyle),
        ];
    }

    /**
     * @param  array<int, string>  $cells
     */
    private function buildRowXml(int $rowNum, array $cells, int $height = 19): string
    {
        return '<row r="'.$rowNum.'" ht="'.$height.'" customHeight="1">'.implode('', $cells).'</row>';
    }

    private function inlineStringCell(string $ref, string $value, int $styleIndex): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '';
        $escaped = htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<c r="'.$ref.'" t="inlineStr" s="'.$styleIndex.'"><is><t>'.$escaped.'</t></is></c>';
    }

    private function numericCell(string $ref, float $value, int $styleIndex): string
    {
        return '<c r="'.$ref.'" t="n" s="'.$styleIndex.'"><v>'.$value.'</v></c>';
    }

    /**
     * Sanitize and deduplicate an Excel worksheet title (max 31 chars, no invalid chars).
     *
     * @param  array<int, string>  $usedNames
     */
    private function uniqueSheetName(string $name, array $usedNames): string
    {
        $sanitized = preg_replace('/[\\\\\/\?\*\:\[\]]/', ' ', $name) ?? 'Sheet';
        $sanitized = trim(preg_replace('/\s+/', ' ', $sanitized) ?? 'Sheet');
        $base = mb_substr($sanitized ?: 'Sheet', 0, 31);

        if (! in_array($base, $usedNames, true)) {
            return $base;
        }

        $counter = 2;
        do {
            $suffix = ' ('.$counter.')';
            $candidate = mb_substr($base, 0, 31 - strlen($suffix)).$suffix;
            $counter++;
        } while (in_array($candidate, $usedNames, true));

        return $candidate;
    }

    private function buildContentTypesXml(int $sheetCount): string
    {
        $sheetOverrides = '';
        for ($i = 1; $i <= $sheetCount; $i++) {
            $sheetOverrides .= '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .$sheetOverrides
            .'</Types>';
    }

    private function buildRootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    /**
     * @param  array<int, array{name: string, xml: string}>  $sheets
     */
    private function buildWorkbookXml(array $sheets): string
    {
        $sheetTags = '';
        foreach ($sheets as $index => $sheet) {
            $sheetId = $index + 1;
            $escapedName = htmlspecialchars($sheet['name'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $sheetTags .= '<sheet name="'.$escapedName.'" sheetId="'.$sheetId.'" r:id="rId'.$sheetId.'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheetTags.'</sheets>'
            .'</workbook>';
    }

    private function buildWorkbookRelsXml(int $sheetCount): string
    {
        $rels = '';
        for ($i = 1; $i <= $sheetCount; $i++) {
            $rels .= '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
        }
        $styleRelId = $sheetCount + 1;
        $rels .= '<Relationship Id="rId'.$styleRelId.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$rels
            .'</Relationships>';
    }

    private function buildStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1">'
            .'<numFmt numFmtId="164" formatCode="&quot;Rp &quot;#,##0;(&quot;Rp &quot;#,##0);&quot;Rp 0&quot;"/>'
            .'</numFmts>'
            .'<fonts count="6">'
            .'<font><sz val="10"/><color rgb="FF1E293B"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="13"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="10"/><color rgb="FF047857"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="10"/><color rgb="FFBE123C"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="7">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF059669"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFDB2777"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF1E293B"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="2">'
            .'<border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border>'
            .'<left style="thin"><color rgb="FFCBD5E1"/></left>'
            .'<right style="thin"><color rgb="FFCBD5E1"/></right>'
            .'<top style="thin"><color rgb="FFCBD5E1"/></top>'
            .'<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
            .'<diagonal/>'
            .'</border>'
            .'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="13">'
            // 0: default
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            // 1: title
            .'<xf numFmtId="0" fontId="1" fillId="5" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 2: section user (emerald)
            .'<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 3: section partner (pink)
            .'<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 4: table header (dark slate)
            .'<xf numFmtId="0" fontId="2" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 5: cell text
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 6: cell center
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 7: currency income
            .'<xf numFmtId="164" fontId="3" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 8: currency expense
            .'<xf numFmtId="164" fontId="4" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 9: summary label
            .'<xf numFmtId="0" fontId="5" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 10: summary income
            .'<xf numFmtId="164" fontId="3" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 11: summary expense
            .'<xf numFmtId="164" fontId="4" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 12: summary net
            .'<xf numFmtId="164" fontId="5" fillId="6" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            .'</cellXfs>'
            .'</styleSheet>';
    }
}
