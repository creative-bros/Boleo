<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Carbon;
use RuntimeException;
use ZipArchive;

/** Uses the supplied workbook's fonts, fills, widths, merged headings and number formats. */
class BillingWorkbook
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    public function create(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'boleo-base-');
        if (! copy(resource_path('templates/billing-base.xlsx'), $path)) {
            throw new RuntimeException('No fue posible preparar el archivo Excel.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('No fue posible abrir la plantilla Excel.');
        }
        try {
            $doc = new DOMDocument;
            $doc->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'));
            $xpath = new DOMXPath($doc);
            $xpath->registerNamespace('m', self::NS);
            $sheetData = $xpath->query('//m:sheetData')->item(0);
            $header = $xpath->query('m:row[@r="2"]', $sheetData)->item(0);
            $prototype = $xpath->query('m:row[@r="3"]', $sheetData)->item(0);
            $columns = [];
            foreach ($xpath->query('m:c', $header) as $cell) {
                $column = preg_replace('/\d+/', '', $cell->getAttribute('r'));
                $value = $xpath->evaluate('string(m:v | m:is/m:t)', $cell);
                $columns[$column] = ['header' => $value, 'style' => $cell->getAttribute('s')];
            }
            $styles = [];
            foreach ($xpath->query('m:c', $prototype) as $cell) {
                $styles[preg_replace('/\d+/', '', $cell->getAttribute('r'))] = $cell->getAttribute('s');
            }
            $sheetData->removeChild($prototype);
            $lastTemplateMonth = '2026-06';
            $additional = [];
            foreach ($entries as $entry) {
                foreach ($entry['rows'] as $row) {
                    if (($row['receipt_type'] ?? 'ordinaria') === 'ordinaria' && ! empty($row['period_month'])) {
                        $month = sprintf('%04d-%02d', $row['period_year'], $row['period_month']);
                        if ($month > $lastTemplateMonth) {
                            $additional[$month] = true;
                        }
                    }
                }
            }
            ksort($additional);
            $added = count($additional);
            $totalIndex = self::index('DH') + $added;
            $totalColumn = self::column($totalIndex);
            // Insert newer periods immediately before TOTAL ADEUDO; move the annuality block together.
            if ($added) {
                foreach ($xpath->query('m:row', $sheetData) as $row) {
                    foreach ($xpath->query('m:c', $row) as $cell) {
                        $old = preg_replace('/\d+/', '', $cell->getAttribute('r'));
                        if (self::index($old) >= self::index('DH')) {
                            $cell->setAttribute('r', self::column(self::index($old) + $added).$row->getAttribute('r'));
                        }
                    }
                }
                foreach ($xpath->query('//m:mergeCell') as $merge) {
                    $merge->setAttribute('ref', preg_replace_callback('/([A-Z]+)(\d+)/', fn ($m) => self::column(self::index($m[1]) + (self::index($m[1]) >= self::index('DH') ? $added : 0)).$m[2], $merge->getAttribute('ref')));
                }
                foreach ($xpath->query('//m:cols/m:col') as $col) {
                    $min = (int) $col->getAttribute('min');
                    $max = (int) $col->getAttribute('max');
                    if ($min >= self::index('DH')) {
                        $col->setAttribute('min', (string) ($min + $added));
                    }
                    if ($max >= self::index('DH')) {
                        $col->setAttribute('max', (string) ($max + $added));
                    }
                }
                $offset = 0;
                foreach (array_keys($additional) as $month) {
                    $column = self::column(self::index('DH') + $offset++);
                    $serial = Carbon::parse('1899-12-30')->diffInDays(Carbon::parse($month.'-01'));
                    $cell = $this->cell($doc, $column.'2', $serial, $columns['DG']['style']);
                    $before = $xpath->query('m:c[@r="'.$totalColumn.'2"]', $header)->item(0);
                    $header->insertBefore($cell, $before);
                }
            }
            $periodColumns = [];
            foreach ($columns as $column => $meta) {
                if (is_numeric($meta['header']) && (float) $meta['header'] > 40000 && self::index($column) < self::index('DH')) {
                    $periodColumns[Carbon::parse('1899-12-30')->addDays((int) $meta['header'])->format('Y-m')] = $column;
                }
            }
            foreach (array_keys($additional) as $i => $month) {
                $periodColumns[$month] = self::column(self::index('DH') + $i);
            }
            $rowNumber = 3;
            foreach ($entries as $entry) {
                $values = [];
                $unit = $entry['unit'];
                $account = $entry['account'];
                $payload = $account?->raw_payload ?? [];
                $lookup = [];
                foreach ($payload as $key => $value) {
                    $lookup[mb_strtoupper(trim((string) $key))] = $value;
                }
                $values['A'] = (string) ($unit?->unit_number ?? $account?->unit_number ?? '');
                $values['B'] = $lookup['LUZ AREA COMUN 980100903258'] ?? '';
                $values['C'] = $unit?->vehicle_tag ?: ($lookup['TAG'] ?? '');
                $values['D'] = $unit?->tower ?? $account?->tower ?? '';
                $values['E'] = $unit?->sub_tower ?? $lookup['SUB TORRE'] ?? '';
                $values['F'] = $unit?->owner_name ?? $account?->owner_name ?? '';
                $total = 0.0;
                foreach ($entry['rows'] as $statement) {
                    $pending = max((float) ($statement['pending_raw'] ?? $statement['debt_raw'] ?? 0), 0);
                    $total += $pending;
                    if (($statement['receipt_type'] ?? (empty($statement['period_month']) ? 'extraordinaria' : 'ordinaria')) === 'extraordinaria') {
                        $column = 'CX';
                    } elseif (! empty($statement['period_month'])) {
                        $month = sprintf('%04d-%02d', $statement['period_year'], $statement['period_month']);
                        $column = $periodColumns[$month] ?? 'G';
                    } else {
                        $column = 'G';
                    }
                    $values[$column] = ($values[$column] ?? 0) + $pending;
                }
                $values[$totalColumn] = $total;
                $values[self::column($totalIndex + 1)] = $values['A'];
                $values[self::column($totalIndex + 2)] = $values['F'];
                for ($year = 2020; $year <= 2026; $year++) {
                    $values[self::column($totalIndex + 3 + $year - 2020)] = $lookup[(string) $year] ?? $lookup['ANUALIDAD '.$year] ?? '';
                }
                $values[self::column($totalIndex + 10)] = $lookup['ESTATUS'] ?? ($total > 0 ? 'Con adeudo' : 'Al corriente');
                $values[self::column($totalIndex + 11)] = $lookup['OBSERVACIONES DEL 18 DE MARZO AL 8 DE MAYO DE 2023'] ?? $account?->notes ?? '';
                $row = $doc->createElementNS(self::NS, 'row');
                $row->setAttribute('r', (string) $rowNumber);
                $row->setAttribute('ht', '15');
                $row->setAttribute('customHeight', '1');
                for ($i = 1; $i <= $totalIndex + 11; $i++) {
                    $column = self::column($i);
                    $original = $i >= $totalIndex ? self::column($i - $added) : $column;
                    $cell = $this->cell($doc, $column.$rowNumber, $values[$column] ?? '', $styles[$original] ?? $styles['DG']);
                    if ($i === $totalIndex) {
                        $formula = $doc->createElementNS(self::NS, 'f');
                        $formula->appendChild($doc->createTextNode('SUM(G'.$rowNumber.':'.self::column($totalIndex - 1).$rowNumber.')'));
                        $cell->insertBefore($formula, $cell->firstChild);
                    }
                    $row->appendChild($cell);
                }
                $sheetData->appendChild($row);
                $rowNumber++;
            }
            $xpath->query('//m:dimension')->item(0)->setAttribute('ref', 'A1:'.self::column($totalIndex + 11).max($rowNumber - 1, 2));
            $zip->addFromString('xl/worksheets/sheet1.xml', $doc->saveXML());
        } catch (\Throwable $exception) {
            $zip->close();
            unlink($path);
            throw $exception;
        }
        $zip->close();

        return $path;
    }

    private function cell(DOMDocument $doc, string $reference, mixed $value, string $style): DOMElement
    {
        $cell = $doc->createElementNS(self::NS, 'c');
        $cell->setAttribute('r', $reference);
        $cell->setAttribute('s', $style ?: '0');
        if (is_int($value) || is_float($value)) {
            $node = $doc->createElementNS(self::NS, 'v');
            $node->appendChild($doc->createTextNode((string) $value));
            $cell->appendChild($node);
        } else {
            $cell->setAttribute('t', 'inlineStr');
            $inline = $doc->createElementNS(self::NS, 'is');
            $text = $doc->createElementNS(self::NS, 't');
            $text->appendChild($doc->createTextNode((string) ($value ?? '')));
            $inline->appendChild($text);
            $cell->appendChild($inline);
        }

        return $cell;
    }

    private static function index(string $column): int
    {
        $index = 0;
        foreach (str_split($column) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }

        return $index;
    }

    private static function column(int $index): string
    {
        $column = '';
        while ($index > 0) {
            $index--;
            $column = chr(65 + $index % 26).$column;
            $index = intdiv($index, 26);
        }

        return $column;
    }
}
