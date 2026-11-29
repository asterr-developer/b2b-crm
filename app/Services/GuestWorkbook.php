<?php

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

class GuestWorkbook
{
    public function csv(UploadedFile $file): string
    {
        if (! class_exists(ZipArchive::class) || ! function_exists('simplexml_load_string')) {
            $this->invalid('Для XLSX нужны расширения PHP zip и SimpleXML. Пока можно загрузить CSV.');
        }
        $zip = new ZipArchive;
        if ($zip->open($file->getPathname(), ZipArchive::RDONLY) !== true) {
            $this->invalid();
        }
        try {
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $firstSheet = $workbook->sheets->sheet[0] ?? null;
            $sheetId = (string) ($firstSheet?->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
            $relationships = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
            $target = '';
            foreach ($relationships->Relationship as $relation) {
                if ((string) $relation['Id'] === $sheetId && str_ends_with((string) $relation['Type'], '/worksheet')
                    && (string) $relation['TargetMode'] !== 'External') {
                    $target = (string) $relation['Target'];
                    break;
                }
            }
            $target = str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target;
            if (! preg_match('~^xl/worksheets/[a-zA-Z0-9_-]+\.xml$~D', $target)) {
                $this->invalid();
            }
            $sheet = $this->xml($zip, $target);
            $uses1904 = in_array((string) ($workbook->workbookPr['date1904'] ?? ''), ['1', 'true'], true);
            $epoch = new DateTimeImmutable($uses1904 ? '1904-01-01' : '1899-12-30');
            $strings = $this->xml($zip, 'xl/sharedStrings.xml', false);
            $shared = [];
            foreach ($strings?->si ?? [] as $value) {
                $shared[] = $this->label($value);
            }
            $csv = fopen('php://temp', 'w+');
            try {
                $line = 0;
                foreach ($sheet->sheetData->row as $row) {
                    if (++$line > 2001) {
                        $this->invalid('В файле должно быть не более 2000 строк с гостями.');
                    }
                    $columns = [];
                    foreach ($row->c as $cell) {
                        if (! preg_match('/^([A-E])[1-9][0-9]*$/D', (string) $cell['r'], $match)) {
                            if (isset($cell->v) || isset($cell->is) || isset($cell->f)) {
                                $this->invalid();
                            }
                            continue;
                        }
                        if (isset($cell->f)) {
                            $this->invalid('Замените формулы значениями перед импортом.');
                        }
                        $index = ord($match[1]) - ord('A');
                        $value = match ((string) $cell['t']) {
                            's' => $shared[(int) $cell->v] ?? '',
                            'inlineStr' => $this->label($cell->is),
                            default => (string) $cell->v,
                        };
                        if ($index >= 3 && preg_match('/^\d{1,5}$/D', $value) && ($uses1904 || (int) $value >= 61)) {
                            $value = $epoch->modify('+'.$value.' days')->format('Y-m-d');
                        }
                        $columns[$index] = $value;
                    }
                    if ($line === 1) {
                        $width = isset($columns[3]) || isset($columns[4]) ? 5 : 3;
                    }
                    if ($width === 3 && (($columns[3] ?? '') !== '' || ($columns[4] ?? '') !== '')) {
                        $this->invalid('Добавьте заголовки arrival и departure для столбцов с датами.');
                    }
                    $values = array_map(fn ($index) => $columns[$index] ?? '', range(0, $width - 1));
                    if (count($columns) !== 0 && array_filter($values, fn ($value) => $value !== '') !== []) {
                        fputcsv($csv, $values, escape: '');
                    }
                }
                rewind($csv);

                return stream_get_contents($csv);
            } finally {
                fclose($csv);
            }
        } finally {
            $zip->close();
        }
    }

    private function label(SimpleXMLElement $value): string
    {
        $text = (string) $value->t;
        foreach ($value->r as $part) {
            $text .= (string) $part->t;
        }

        return $text;
    }

    private function xml(ZipArchive $zip, string $path, bool $required = true): ?SimpleXMLElement
    {
        $entry = $zip->statName($path);
        if ($entry === false && ! $required) {
            return null;
        }
        if ($entry === false || $entry['size'] > 2000000) {
            $this->invalid();
        }
        $xml = $zip->getFromName($path, 2000000);
        if ($xml === false || str_contains($xml, "\0") || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            $this->invalid();
        }
        $parsed = @simplexml_load_string($xml, options: LIBXML_NONET);
        if ($parsed === false) {
            $this->invalid();
        }

        return $parsed;
    }

    private function invalid(string $message = 'Проверьте формат XLSX и расположение списка на первом листе.'): never
    {
        throw ValidationException::withMessages(['workbook' => $message]);
    }
}
