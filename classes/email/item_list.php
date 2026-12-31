<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_moderncommerce\email;

/**
 * Render checkout, cart and subscription items from text, never from arbitrary placeholder HTML.
 *
 * @package local_moderncommerce
 * @copyright 2026 Adebare Showemimo
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class item_list {
    /**
     * Read previously queued tables, list items and line-separated names as data only.
     *
     * @param array|string $value Current rows or legacy formatted text.
     * @return array
     */
    private static function rows($value): array {
        if (is_array($value)) {
            return array_values($value);
        }
        $value = trim((string)$value);
        if (preg_match('/^<(?:table|li)\b/i', $value)) {
            $doc = new \DOMDocument();
            $doc->loadHTML('<meta charset="utf-8">' . $value, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $rows = [];
            foreach ($doc->getElementsByTagName('tr') as $tr) {
                $cells = $tr->getElementsByTagName('td');
                if ($cells->length === 2) {
                    $rows[] = ['name' => $cells->item(0)->textContent, 'price' => $cells->item(1)->textContent];
                }
            }
            if (!$rows) {
                foreach ($doc->getElementsByTagName('li') as $li) {
                    $rows[] = $li->textContent;
                }
            }
            return $rows;
        }
        return preg_split('/(?:<br\s*\/?>|\R)\s*(?:- )?/i', preg_replace('/^- /', '', $value), -1, PREG_SPLIT_NO_EMPTY);
    }

    /**
     * Render the order table with inline styles for mail clients that strip style sheets.
     *
     * @param array $rows Course names and formatted amounts.
     * @return string
     */
    public static function table(array $rows): string {
        if (!$rows) {
            return '';
        }
        $cell = 'padding:10px 12px;border-bottom:1px solid #dce3ea;vertical-align:top;';
        $left = $cell . 'text-align:left;overflow-wrap:anywhere;word-break:break-word;';
        $right = $cell . 'text-align:right;width:32%;overflow-wrap:anywhere;';
        $html = '<table width="100%" cellpadding="0" cellspacing="0"'
            . ' style="width:100%;border-collapse:collapse;margin:16px 0;font:inherit;color:inherit;">'
            . '<thead><tr style="background:#f1f4f7;">'
            . '<th scope="col" style="' . $left . '">' . s(get_string('course', 'local_moderncommerce')) . '</th>'
            . '<th scope="col" style="' . $right . '">' . s(get_string('price', 'local_moderncommerce')) . '</th>'
            . '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr><td style="' . $left . '">' . s((string)$row['name']) . '</td>'
                . '<td style="' . $right . '">' . s((string)$row['price']) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /**
     * Adapt to the enclosing element in both installed and new templates.
     *
     * @param array|string $value Item data.
     * @param string $container Surrounding list, preformatted block, or empty for a standalone placeholder.
     * @return string
     */
    public static function render($value, string $container = ''): string {
        $rows = self::rows($value);
        if (!$rows) {
            return '';
        }
        if ($container === '' && isset($rows[0]['name'], $rows[0]['price'])) {
            return self::table($rows);
        }
        $lines = [];
        foreach ($rows as $row) {
            $text = is_array($row) ? ($row['name'] ?? '') . ' ' . ($row['price'] ?? '') : $row;
            $lines[] = htmlspecialchars(trim((string)$text), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
        }
        if ($container === 'pre') {
            return '- ' . implode("\n- ", $lines);
        }
        if ($container === 'ul' || $container === 'ol') {
            return '<li>' . implode('</li><li>', $lines) . '</li>';
        }
        return implode('<br>', $lines);
    }
}
