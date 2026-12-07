<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

namespace Glpi\Asset;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;
use Safe\DateTimeImmutable;
use ZipArchive;

use function Safe\copy;
use function Safe\tempnam;
use function Safe\unlink;

final class ComputerHandoverDocument
{
    private const WORD_NAMESPACE = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * @param list<array{
     *     description: string,
     *     unit: string,
     *     quantity: int,
     *     department: string,
     *     note: string
     * }> $computer_rows
     */
    public function generate(array $computer_rows, string $sender, string $recipient): string
    {
        if ($computer_rows === []) {
            throw new RuntimeException('At least one computer is required to generate a handover document.');
        }

        $template_path = GLPI_ROOT . '/templates/documents/computer_handover_template.docx';
        if (!is_file($template_path)) {
            throw new RuntimeException('The computer handover document template is missing.');
        }

        $output_path = tempnam(GLPI_TMP_DIR, 'computer_handover_');

        $archive = new ZipArchive();
        $archive_is_open = false;
        $document_is_ready = false;

        try {
            copy($template_path, $output_path);

            if ($archive->open($output_path) !== true) {
                throw new RuntimeException('Unable to open the computer handover document template.');
            }
            $archive_is_open = true;

            $document_xml = $archive->getFromName('word/document.xml');
            if ($document_xml === false) {
                throw new RuntimeException('The computer handover document template is invalid.');
            }

            $document = new DOMDocument();
            if (!$document->loadXML($document_xml, LIBXML_NONET)) {
                throw new RuntimeException('Unable to read the computer handover document template.');
            }

            $xpath = new DOMXPath($document);
            if (!$xpath->registerNamespace('w', self::WORD_NAMESPACE)) {
                throw new RuntimeException('Unable to read the computer handover document template.');
            }

            $this->replaceHeaderText($xpath, $sender, $recipient);
            $this->replaceComputerRows($xpath, $computer_rows);

            $document_xml = $document->saveXML();
            if ($document_xml === false || !$archive->addFromString('word/document.xml', $document_xml)) {
                throw new RuntimeException('Unable to generate the computer handover document.');
            }

            if (!$archive->close()) {
                throw new RuntimeException('Unable to save the computer handover document.');
            }

            $archive_is_open = false;
            $document_is_ready = true;
            return $output_path;
        } finally {
            if ($archive_is_open) {
                $archive->close();
            }
            if (!$document_is_ready && is_file($output_path)) {
                unlink($output_path);
            }
        }
    }

    private function replaceHeaderText(DOMXPath $xpath, string $sender, string $recipient): void
    {
        $paragraphs = $xpath->query('//w:p');
        if ($paragraphs === false) {
            throw new RuntimeException('Unable to read the computer handover document template.');
        }

        $date_replaced = false;
        $sender_replaced = false;
        $recipient_replaced = false;
        $date = new DateTimeImmutable();

        foreach ($paragraphs as $paragraph) {
            if (!$paragraph instanceof DOMElement) {
                continue;
            }

            $paragraph_text = $this->getNodeText($xpath, $paragraph);
            if (str_starts_with($paragraph_text, 'Hôm nay, ngày ')) {
                $this->replaceNodeText(
                    $xpath,
                    $paragraph,
                    sprintf(
                        'Hôm nay, ngày %s tháng %s năm %s, chúng tôi gồm có:',
                        $date->format('d'),
                        $date->format('m'),
                        $date->format('Y')
                    )
                );
                $date_replaced = true;
            } elseif (str_starts_with($paragraph_text, 'Bên giao:')) {
                $this->replaceNodeText($xpath, $paragraph, 'Bên giao: ' . $sender);
                $sender_replaced = true;
            } elseif (str_starts_with($paragraph_text, 'Bên nhận:')) {
                $this->replaceNodeText($xpath, $paragraph, 'Bên nhận: ' . $recipient);
                $recipient_replaced = true;
            }
        }

        if (!$date_replaced || !$sender_replaced || !$recipient_replaced) {
            throw new RuntimeException('The computer handover document template is missing required fields.');
        }
    }

    /**
     * @param list<array{
     *     description: string,
     *     unit: string,
     *     quantity: int,
     *     department: string,
     *     note: string
     * }> $computer_rows
     */
    private function replaceComputerRows(DOMXPath $xpath, array $computer_rows): void
    {
        $tables = $xpath->query('//w:tbl');
        if ($tables === false) {
            throw new RuntimeException('Unable to read the computer handover document table.');
        }

        $expected_headers = ['STT', 'Nội Dung', 'ĐVT', 'Số lượng', 'Bộ phận', 'Ghi chú'];
        $target_table = null;
        $template_row = null;

        foreach ($tables as $table) {
            if (!$table instanceof DOMElement) {
                continue;
            }

            $rows = $xpath->query('./w:tr', $table);
            if ($rows === false || $rows->length < 2) {
                continue;
            }

            $header_row = $rows->item(0);
            $candidate_row = $rows->item(1);
            if (!$header_row instanceof DOMElement || !$candidate_row instanceof DOMElement) {
                continue;
            }

            $header_cells = $xpath->query('./w:tc', $header_row);
            if ($header_cells === false || $header_cells->length !== count($expected_headers)) {
                continue;
            }

            $actual_headers = [];
            foreach ($header_cells as $header_cell) {
                if (!$header_cell instanceof DOMElement) {
                    throw new RuntimeException('The computer handover document template has an invalid header row.');
                }
                $actual_headers[] = $this->getNodeText($xpath, $header_cell);
            }

            if ($actual_headers === $expected_headers) {
                $target_table = $table;
                $template_row = $candidate_row;
                break;
            }
        }

        if (!$target_table instanceof DOMElement || !$template_row instanceof DOMElement) {
            throw new RuntimeException('The computer handover document template is missing its computer table.');
        }

        $template_cells = $xpath->query('./w:tc', $template_row);
        $parent = $template_row->parentNode;
        if ($template_cells === false || $template_cells->length !== count($expected_headers) || $parent === null) {
            throw new RuntimeException('The computer handover document template has an invalid computer row.');
        }

        foreach ($computer_rows as $index => $computer_row) {
            $new_row = $template_row->cloneNode(true);
            if (!$new_row instanceof DOMElement) {
                throw new RuntimeException('Unable to create a computer row in the handover document.');
            }

            $cells = $xpath->query('./w:tc', $new_row);
            if ($cells === false || $cells->length !== count($expected_headers)) {
                throw new RuntimeException('The computer handover document template has an invalid computer row.');
            }

            $values = [
                (string) ($index + 1),
                $computer_row['description'],
                $computer_row['unit'],
                (string) $computer_row['quantity'],
                $computer_row['department'],
                $computer_row['note'],
            ];
            for ($cell_index = 0; $cell_index < $cells->length; $cell_index++) {
                $cell = $cells->item($cell_index);
                if (!$cell instanceof DOMElement) {
                    throw new RuntimeException('The computer handover document template has an invalid computer row.');
                }
                $this->replaceNodeText($xpath, $cell, $values[$cell_index]);
            }

            $parent->insertBefore($new_row, $template_row);
        }

        $parent->removeChild($template_row);
    }

    private function getNodeText(DOMXPath $xpath, DOMNode $node): string
    {
        $text_nodes = $xpath->query('.//w:t', $node);
        if ($text_nodes === false) {
            throw new RuntimeException('Unable to read text from the computer handover document template.');
        }

        $text = '';
        foreach ($text_nodes as $text_node) {
            if ($text_node instanceof DOMElement) {
                $text .= $text_node->textContent;
            }
        }

        return trim($text);
    }

    private function replaceNodeText(DOMXPath $xpath, DOMNode $node, string $value): void
    {
        $text_nodes = $xpath->query('.//w:t', $node);
        if ($text_nodes === false || $text_nodes->length === 0) {
            throw new RuntimeException('The computer handover document template contains an empty text field.');
        }

        $first_text_node = $text_nodes->item(0);
        if (!$first_text_node instanceof DOMElement) {
            throw new RuntimeException('The computer handover document template contains an invalid text field.');
        }

        $first_text_node->nodeValue = $value;
        for ($index = 1; $index < $text_nodes->length; $index++) {
            $text_node = $text_nodes->item($index);
            if ($text_node instanceof DOMElement) {
                $text_node->nodeValue = '';
            }
        }
    }
}
