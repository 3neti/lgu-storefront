<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

class PermitQuestionWorkbook
{
    private const HEADERS = [
        'Questions' => ['key', 'label', 'help', 'type', 'units', 'minimum', 'maximum', 'precision', 'choices'],
        'Question assignments' => ['question', 'target', 'target_key', 'scope', 'required', 'commissioning_category'],
    ];

    public function read(string $file): array
    {
        return $this->readSheets($file, self::HEADERS);
    }

    public function readSheets(string $file, array $headers): array
    {
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            $this->fail('Upload a valid Excel workbook.');
        }
        try {
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $relationships = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
            $paths = [];
            foreach ($relationships->Relationship as $relationship) {
                if (str_ends_with((string) $relationship['Type'], '/worksheet') && ! isset($relationship['TargetMode'])) {
                    $path = preg_replace('~^/?xl/~', '', (string) $relationship['Target']);
                    if (preg_match('~\Aworksheets/[a-zA-Z0-9_.-]+\.xml\z~', $path)) {
                        $paths[(string) $relationship['Id']] = 'xl/'.$path;
                    }
                }
            }

            $shared = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach ($this->nodes($this->xml($zip, 'xl/sharedStrings.xml'), './x:si') as $item) {
                    $shared[] = $this->text($item);
                }
            }

            $sheets = [];
            foreach ($this->nodes($workbook, './x:sheets/x:sheet') as $sheet) {
                $name = (string) $sheet['name'];
                if (! isset($headers[$name])) {
                    continue;
                }
                $id = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                if (isset($sheets[$name]) || ! isset($paths[$id])) {
                    $this->fail("Cannot read the {$name} sheet.");
                }
                $sheets[$name] = $this->rows($this->xml($zip, $paths[$id]), $name, $shared, $headers[$name]);
            }

            if (count($sheets) !== count($headers)) {
                $this->fail('Include the required sheets: '.implode(', ', array_keys($headers)).'.');
            }

            return $sheets;
        } finally {
            $zip->close();
        }
    }

    private function rows(SimpleXMLElement $sheet, string $name, array $shared, array $expectedHeaders): array
    {
        $rows = [];
        $header = null;
        foreach ($this->nodes($sheet, './x:sheetData/x:row') as $row) {
            $number = (int) $row['r'];
            $values = [];
            foreach ($this->nodes($row, './x:c') as $cell) {
                if ($this->nodes($cell, './x:f') || (string) $cell['t'] === 'e') {
                    $this->fail("Use plain values in {$name}, row {$number}.");
                }
                if (! preg_match('/\A([A-Z]+)[0-9]+\z/', (string) $cell['r'], $address)) {
                    $this->fail("Invalid cell address in {$name}, row {$number}.");
                }
                $value = (string) ($this->nodes($cell, './x:v')[0] ?? '');
                $values[$address[1]] = trim(match ((string) $cell['t']) {
                    'inlineStr' => $this->text($this->nodes($cell, './x:is')[0] ?? $this->fail("Invalid inline text in {$name}, row {$number}.")),
                    's' => $shared[(int) $value] ?? $this->fail("Invalid shared text in {$name}, row {$number}."),
                    default => $value,
                });
            }
            $values = array_filter($values, fn ($value) => $value !== '');
            if (! $values) {
                continue;
            }
            if ($header === null) {
                $header = $values;
                if (count($header) !== count($expectedHeaders) || array_diff($expectedHeaders, $header)) {
                    $this->fail("Check the column headings in {$name}.");
                }

                continue;
            }
            if (array_diff_key($values, $header)) {
                $this->fail("Unexpected column in {$name}, row {$number}.");
            }
            $rows[$number] = array_combine($header, array_map(fn ($column) => $values[$column] ?? null, array_keys($header)));
            if (count($rows) > 500) {
                $this->fail("Use up to 500 rows in {$name}.");
            }
        }
        if ($rows === []) {
            $this->fail("Add at least one data row in {$name}.");
        }

        return $rows;
    }

    private function xml(ZipArchive $zip, string $path): SimpleXMLElement
    {
        $entry = $zip->statName($path);
        if (! $entry || $entry['size'] > 2_000_000) {
            $this->fail('A required workbook component is missing or too large.');
        }
        $bytes = $zip->getFromName($path);
        // XLSX XML parts use UTF-8. Reject DTDs and NUL bytes before parsing.
        $xml = $bytes && ! str_contains($bytes, "\0") && stripos($bytes, '<!DOCTYPE') === false
            ? simplexml_load_string($bytes, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            : false;

        return $xml === false ? $this->fail('The workbook contains invalid XML.') : $xml;
    }

    private function text(SimpleXMLElement $item): string
    {
        return implode('', array_map('strval', $this->nodes($item, './x:t | ./x:r/x:t')));
    }

    private function nodes(SimpleXMLElement $xml, string $path): array
    {
        $xml->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        return $xml->xpath($path) ?: [];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['workbook' => $message]);
    }
}
