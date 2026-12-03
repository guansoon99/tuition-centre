<?php

namespace App\Exports\Concerns;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

/**
 * For exports that implement WithCustomValueBinder: a cell value starting
 * with "=" is written as text, never as a formula.
 *
 * Names and other text come from imported spreadsheets, so a row named
 * =HYPERLINK("http://...","Click") would otherwise turn into a live formula
 * on the computer of whoever opens the export. Everything else (numbers,
 * dates, plain text) is written exactly as before.
 */
trait WritesFormulasAsText
{
    public function bindValue(Cell $cell, $value)
    {
        if (is_string($value) && str_starts_with($value, '=')) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return (new DefaultValueBinder)->bindValue($cell, $value);
    }
}
