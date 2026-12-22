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

    public function createDetail(array $headers, array $rows, string $condominium): string
    {
        $rows = array_values(array_filter($rows, static fn (array $row): bool => self::isDepartmentNumber($row[2] ?? '')));
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp((string) $a[1], (string) $b[1])
            ?: strnatcasecmp((string) $a[2], (string) $b[2])
            ?: strcmp((string) $a[4], (string) $b[4]));
        $path = tempnam(sys_get_temp_dir(), 'boleo-detail-');
        if (! copy(resource_path('templates/billing-base.xlsx'), $path)) {
            throw new RuntimeException('No fue posible preparar el desglose Excel.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            @unlink($path);
            throw new RuntimeException('No fue posible abrir el desglose Excel.');
        }
        try {
            $styles = $this->rowStyles($zip, ['text' => '34', 'money' => '35'], 'Arial');
            $doc = new DOMDocument('1.0', 'UTF-8');
            $sheet = $doc->createElementNS(self::NS, 'worksheet');
            $doc->appendChild($sheet);
            $last = max(count($rows) + 3, 3);
            $dimension = $doc->createElementNS(self::NS, 'dimension');
            $dimension->setAttribute('ref', 'A1:K'.$last);
            $sheet->appendChild($dimension);
            $views = $doc->createElementNS(self::NS, 'sheetViews');
            $view = $doc->createElementNS(self::NS, 'sheetView');
            $view->setAttribute('workbookViewId', '0');
            $view->setAttribute('showGridLines', '0');
            $view->setAttribute('zoomScale', '90');
            $pane = $doc->createElementNS(self::NS, 'pane');
            foreach (['ySplit' => '3', 'topLeftCell' => 'A4', 'activePane' => 'bottomLeft', 'state' => 'frozen'] as $key => $value) {
                $pane->setAttribute($key, $value);
            }
            $view->appendChild($pane);
            $selection = $doc->createElementNS(self::NS, 'selection');
            foreach (['pane' => 'bottomLeft', 'activeCell' => 'A4', 'sqref' => 'A4'] as $key => $value) {
                $selection->setAttribute($key, $value);
            }
            $view->appendChild($selection);
            $views->appendChild($view);
            $sheet->appendChild($views);
            $columns = $doc->createElementNS(self::NS, 'cols');
            foreach ([27, 9, 15, 42, 14, 32, 18, 18, 18, 20, 48] as $index => $width) {
                $column = $doc->createElementNS(self::NS, 'col');
                foreach (['min' => $index + 1, 'max' => $index + 1, 'width' => $width, 'customWidth' => 1] as $key => $value) {
                    $column->setAttribute($key, (string) $value);
                }
                $columns->appendChild($column);
            }
            $sheet->appendChild($columns);
            $data = $doc->createElementNS(self::NS, 'sheetData');
            foreach ([['DESGLOSE MENSUAL DE COBRANZA'], [$condominium.' · Emitido el '.now('America/Mexico_City')->format('d/m/Y')], $headers, ...$rows] as $index => $values) {
                $number = $index + 1;
                $row = $doc->createElementNS(self::NS, 'row');
                $row->setAttribute('r', (string) $number);
                $row->setAttribute('ht', $number === 1 ? '36' : ($number === 2 ? '26' : '32'));
                $row->setAttribute('customHeight', '1');
                $color = ($values[8] ?? '') === '' ? 'unknown' : ((float) $values[8] > 0 ? 'pending' : 'paid');
                foreach ($values as $i => $value) {
                    $monetary = $number > 3 && in_array($i, [6, 7, 8], true);
                    $style = $number === 1 ? $styles['title'] : ($number <= 3 ? '21' : $styles[$color][$monetary ? '35' : '34']);
                    if ($monetary && $value !== '' && $value !== null) {
                        $value = (float) $value;
                    }
                    $row->appendChild($this->cell($doc, self::column($i + 1).$number, $value, $style));
                }
                $data->appendChild($row);
            }
            $sheet->appendChild($data);
            $filter = $doc->createElementNS(self::NS, 'autoFilter');
            $filter->setAttribute('ref', 'A3:K'.$last);
            $sheet->appendChild($filter);
            $merges = $doc->createElementNS(self::NS, 'mergeCells');
            $merges->setAttribute('count', '2');
            foreach (['A1:K1', 'A2:K2'] as $reference) {
                $merge = $doc->createElementNS(self::NS, 'mergeCell');
                $merge->setAttribute('ref', $reference);
                $merges->appendChild($merge);
            }
            $sheet->appendChild($merges);
            $zip->addFromString('xl/worksheets/sheet1.xml', $doc->saveXML());
            $workbook = new DOMDocument;
            $workbook->loadXML($zip->getFromName('xl/workbook.xml'));
            $workbook->getElementsByTagName('sheet')->item(0)->setAttribute('name', 'Desglose mensual');
            $zip->addFromString('xl/workbook.xml', $workbook->saveXML());
        } catch (\Throwable $exception) {
            $zip->close();
            @unlink($path);
            throw $exception;
        }
        $zip->close();

        return $path;
    }

    public function create(array $entries): string
    {
        $entries = array_values(array_filter($entries, static function (array $entry): bool {
            $number = trim((string) ($entry['unit']?->unit_number ?? $entry['account']?->unit_number ?? ''));

            // Old imports may contain footer amounts or dates in the department column.
            return self::isDepartmentNumber($number);
        }));
        usort($entries, static function (array $a, array $b): int {
            foreach (['tower', 'sub_tower', 'unit_number'] as $field) {
                $left = (string) ($a['unit']?->$field ?: $a['account']?->$field ?? '');
                $right = (string) ($b['unit']?->$field ?: $b['account']?->$field ?? '');
                $comparison = strnatcasecmp($left, $right);
                if ($comparison !== 0) {
                    return $comparison;
                }
            }

            return 0;
        });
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
            $doc->documentElement->removeAttributeNS('http://schemas.openxmlformats.org/markup-compatibility/2006', 'Ignorable');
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
            $rowStyles = $this->rowStyles($zip, $styles);
            $view = $xpath->query('//m:sheetView')->item(0);
            $view->setAttribute('topLeftCell', 'A1');
            $view->setAttribute('zoomScale', '100');
            $view->setAttribute('showGridLines', '0');
            while ($view->firstChild) {
                $view->removeChild($view->firstChild);
            }
            $pane = $doc->createElementNS(self::NS, 'pane');
            foreach (['xSplit' => '6', 'ySplit' => '2', 'topLeftCell' => 'G3', 'activePane' => 'bottomRight', 'state' => 'frozen'] as $key => $value) {
                $pane->setAttribute($key, $value);
            }
            $view->appendChild($pane);
            $selection = $doc->createElementNS(self::NS, 'selection');
            foreach (['pane' => 'bottomRight', 'activeCell' => 'G3', 'sqref' => 'G3'] as $key => $value) {
                $selection->setAttribute($key, $value);
            }
            $view->appendChild($selection);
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
                $values['D'] = $unit?->tower ?: ($account?->tower ?? '');
                $values['E'] = $unit?->sub_tower ?: ($account?->sub_tower ?? $lookup['SUB TORRE'] ?? '');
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
                $row->setAttribute('ht', '45');
                $row->setAttribute('customHeight', '1');
                $color = $entry['rows'] === [] ? 'unknown' : ($total > 0 ? 'pending' : 'paid');
                for ($i = 1; $i <= $totalIndex + 11; $i++) {
                    $column = self::column($i);
                    $original = $i >= $totalIndex ? self::column($i - $added) : ($i >= self::index('DH') ? 'DG' : $column);
                    $style = $styles[$original] ?? $styles['DG'];
                    $value = $values[$column] ?? ($i >= 7 && $i <= $totalIndex ? 0 : '');
                    $cell = $this->cell($doc, $column.$rowNumber, $value, $rowStyles[$color][$style]);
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
            // Use literal Spanish month labels regardless of the Excel installation's locale.
            $months = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
            foreach ($periodColumns as $period => $column) {
                $cell = $xpath->query('m:c[@r="'.$column.'2"]', $header)->item(0);
                $label = $months[(int) substr($period, 5, 2) - 1].'-'.substr($period, 2, 2);
                $header->replaceChild($this->cell($doc, $column.'2', $label, $columns['H']['style']), $cell);
            }
            $templateCalculation = $xpath->query('//m:c[@r="G1"]')->item(0);
            $templateCalculation->parentNode->replaceChild($this->cell($doc, 'G1', '', $templateCalculation->getAttribute('s')), $templateCalculation);
            // Remove template formatting beyond the exported table from the used sheet area.
            foreach ($xpath->query('m:row/m:c', $sheetData) as $cell) {
                if (self::index(preg_replace('/\d+/', '', $cell->getAttribute('r'))) > $totalIndex + 11) {
                    $cell->parentNode->removeChild($cell);
                }
            }
            foreach ($xpath->query('//m:cols/m:col') as $col) {
                if ((int) $col->getAttribute('min') > $totalIndex + 11) {
                    $col->parentNode->removeChild($col);
                } elseif ((int) $col->getAttribute('max') > $totalIndex + 11) {
                    $col->setAttribute('max', (string) ($totalIndex + 11));
                }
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

    /** Keep the template's borders and accounting formats, with a consistent status color per row. */
    private function rowStyles(ZipArchive $zip, array $styles, ?string $fontFamily = null): array
    {
        $doc = new DOMDocument;
        $doc->loadXML($zip->getFromName('xl/styles.xml'));
        if ($fontFamily !== null) {
            foreach ($doc->getElementsByTagName('font') as $font) {
                $font->getElementsByTagName('name')->item(0)?->setAttribute('val', $fontFamily);
                $font->getElementsByTagName('sz')->item(0)?->setAttribute('val', '10');
            }
        }
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('m', self::NS);
        $formats = $xpath->query('//m:cellXfs')->item(0);
        $result = [];
        foreach (['pending' => '15', 'paid' => '1', 'unknown' => '10'] as $status => $font) {
            foreach (array_unique(array_values($styles)) as $style) {
                $format = $formats->childNodes->item((int) $style)->cloneNode(true);
                $format->setAttribute('fontId', $font);
                $format->setAttribute('applyFont', '1');
                $result[$status][$style] = (string) $formats->childNodes->length;
                $formats->appendChild($format);
            }
        }
        if ($fontFamily !== null) {
            $fonts = $xpath->query('//m:fonts')->item(0);
            $titleFont = $fonts->childNodes->item(10)->cloneNode(true);
            $titleFont->getElementsByTagName('sz')->item(0)->setAttribute('val', '16');
            $titleStyle = $formats->childNodes->item(21)->cloneNode(true);
            $titleStyle->setAttribute('fontId', (string) $fonts->childNodes->length);
            $fonts->appendChild($titleFont);
            $fonts->setAttribute('count', (string) $fonts->childNodes->length);
            $result['title'] = (string) $formats->childNodes->length;
            $formats->appendChild($titleStyle);
        }
        $formats->setAttribute('count', (string) $formats->childNodes->length);
        $zip->addFromString('xl/styles.xml', $doc->saveXML());

        return $result;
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

    private static function isDepartmentNumber(mixed $value): bool
    {
        $number = trim((string) $value);

        return $number !== '' && ! preg_match('/^(?:[$€£]|\d{4}-\d{2}-\d{2}$|\d{1,2}\/\d{1,2}\/\d{2,4}$)/u', $number);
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
