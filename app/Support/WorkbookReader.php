<?php

namespace App\Support;

use Generator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx\Namespaces;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Shared\File;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Takes out of an Excel file what stands in its cells, and nothing else. It goes through a sheet from the top and stops where it has all that was asked for.
 * The library builds the whole sheet in the memory first: a small file with a border down to the last row of Excel needs three gigabytes there.
 */
class WorkbookReader
{
    /** Our tables have fewer. */
    private const COLUMNS = 26;

    /** Five times as much text as the fullest table of ours has. */
    private const MOST = 50 * 1024 * 1024;

    /** Beginnings, ends and texts of elements. A full table of 20 000 rows has less than three million, and in a small file there is room for hundreds of millions. */
    private const STEPS = 5_000_000;

    /** @var list<string> every text stands in the file once, and the cells have its number */
    private array $texts = [];

    /** How much text the cells have said so far. */
    private int $said = 0;

    private int $steps = 0;

    /** @param array<string, int> $parts what the file consists of, by name in small letters: not every program writes a name as it is said in the file */
    public function __construct(private readonly ZipArchive $zip, private readonly array $parts) {}

    /**
     * @param  list<string>  $names  of the sheets. One that the file does not have is not in the answer either
     * @param  int  $rows  how far down they are read
     * @return array<string, array<int, array<int, string|int|float|bool>>> by sheet, row and column. Rows and columns are counted from one, and an empty cell is not there
     */
    public function read(array $names, int $rows): array
    {
        $book = $this->links('')['officeDocument'];
        $links = $this->links($book);
        [$sheets, $calendar] = [[], Date::CALENDAR_WINDOWS_1900];
        foreach ($this->elements($book, 'workbookPr', 'sheet') as $name => $one) {
            if ($name === 'sheet') {
                $sheets[$one->getAttribute('name')] = $links[$one->getAttributeNs('id', Namespaces::SCHEMA_OFFICE_DOCUMENT) ?? $one->getAttributeNs('id', Namespaces::PURL_RELATIONSHIPS) ?? ''] ?? '';
            } elseif (in_array($one->getAttribute('date1904'), ['1', 'true'], true)) {
                $calendar = Date::CALENDAR_MAC_1904;
            }
        }
        // Whoever makes a day out of a number asks the library, and it has to know from which year this file counts.
        Date::setExcelCalendar($calendar);
        if ($sheets = array_intersect_key($sheets, array_flip($names))) {
            $this->readTexts($links['sharedStrings'] ?? '');
        }

        return array_map(fn (string $part) => $this->cells($part, $rows), $sheets);
    }

    /** @return array<string, string> the other parts that a part names, by their id and by their kind */
    private function links(string $part): array
    {
        // Some programs put the book beside its folders.
        [$folder, $links] = [trim(dirname($part), '.'), []];
        foreach ($this->elements(File::realpath("{$folder}/_rels/".basename($part).'.rels', true), 'Relationship') as $one) {
            $target = $one->getAttribute('Target');
            $links[$one->getAttribute('Id')] = $links[basename($one->getAttribute('Type'))] = File::realpath(str_starts_with($target, '/') ? $target : "{$folder}/{$target}", true);
        }

        return $links;
    }

    private function readTexts(string $part): void
    {
        $sound = false;
        foreach ($this->elements($part, 'si', 'rPh', 't') as $name => $one) {
            if ($name === 'si') {
                $this->texts[] = '';
            } elseif ($name === 't' && ! $sound) {
                // Where one word of it is bold, a text stands in pieces.
                $this->texts[array_key_last($this->texts)] .= self::text($one);
            }
            // The piece after this mark says how a Chinese or Japanese word sounds.
            $sound = $name === 'rPh';
        }
    }

    /** @return array<int, array<int, string|int|float|bool>> */
    private function cells(string $part, int $rows): array
    {
        [$cells, $row, $column, $kind] = [[], 0, 0, null];
        foreach ($this->elements($part, 'row', 'c', 'v', 't') as $name => $one) {
            if ($name === 'row') {
                [$row, $column] = [(int) ($one->getAttribute('r') ?? $row + 1), 0];
                if ($row > $rows) {
                    break;
                }
            } elseif ($name === 'c') {
                [$place, $kind] = [$one->getAttribute('r'), $one->getAttribute('t')];
                [$column, $row] = $place === null ? [$column + 1, $row] : Coordinate::indexesFromString($place);
                unset($cells[$row][$column]);
            } elseif ($row <= $rows && $column <= self::COLUMNS) {
                // Next to a formula stands what Excel has counted last. A text may stand in the cell itself, and in pieces as well.
                $value = $name === 'v' ? $this->value($kind, $one->readString()) : self::text($one);
                if ($name === 't' && isset($cells[$row][$column])) {
                    $cells[$row][$column] .= $value;
                } elseif ($value !== '') {
                    $cells[$row][$column] = $value;
                }
            }
        }
        ksort($cells);

        return $cells;
    }

    private function value(?string $kind, string $value): string|int|float|bool
    {
        return match (true) {
            $value === '' || $kind === 'str' || $kind === 'e' => $value,
            $kind === 's' => $this->shared((int) $value),
            $kind === 'b' => $value !== '0',
            $kind === 'd' => Date::convertIsoDate($value),
            default => is_numeric($value) ? $value + 0 : $value,
        };
    }

    private function shared(int $number): string
    {
        $this->said += strlen($this->texts[$number]);

        return $this->said <= self::MOST ? $this->texts[$number] : throw new RuntimeException('One long text in every cell makes gigabytes out of a small file.');
    }

    private static function text(XMLReader $one): string
    {
        return StringHelper::controlCharacterOOXML2PHP($one->readString());
    }

    /** @return Generator<string, XMLReader> every element that is called so, from the first one to the last */
    private function elements(string $part, string ...$names): Generator
    {
        $place = $this->parts[strtolower($part)] ?? null;
        if ($place === null) {
            return;
        }
        $xml = new XMLReader;
        $xml->XML($this->zip->getFromIndex($place));
        while ($xml->read()) {
            if (++$this->steps > self::STEPS) {
                throw new RuntimeException('Millions of empty cells or pieces of a text would keep everybody waiting.');
            }
            if ($xml->nodeType === XMLReader::ELEMENT) {
                if (in_array($name = $xml->localName, $names, true)) {
                    yield $name => $xml;
                }
            } elseif ($xml->nodeType === XMLReader::DOC_TYPE) {
                throw new RuntimeException('Excel writes no document type. It could make a gigabyte out of one line.');
            }
        }
    }
}
