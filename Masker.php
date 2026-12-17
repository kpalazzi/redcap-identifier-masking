<?php
/**
 * Identifier Masking: the parts that don't need REDCap (unit tested in tests/).
 *
 * Everything here works on plain arrays and strings:
 *  - which fields are masked (Identifier fields, plus calculated or copied fields whose
 *    value can be all or part of one; an age calculated from a date of birth isn't masked);
 *  - rewriting REDCap's page output so masked values never reach the browser
 *    (data entry form rows, piped values, report cells, Logging text, search results,
 *    and known values such as participant emails);
 *  - removing masked fields from a data entry save;
 *  - the setup checks shown on the User Rights page and in the Configure dialog.
 *
 * The page formats were read from REDCap 17.5.0 (forms, reports, Logging, search,
 * Participant List) and checked against 17.0.0 on TEST. If a later REDCap version
 * changes a format, the rewrite finds nothing to change and the value shows unmasked,
 * so the browser tests in tests/ should be repeated on each new REDCap version.
 */
namespace HMRI\IdentifierMasking;

class Masker {

    const DEFAULT_MASK = '***';
    const MAX_MASK_LENGTH = 20;

    /**
     * Functions whose result no longer holds the value of the fields inside them: date
     * differences, date parts, lengths and true/false tests. A field used only inside these
     * (or in an if() condition or a comparison) doesn't make the calculation a copy, so
     * e.g. age = rounddown(datediff([dob],[visit_date],'y')) stays visible. Every other
     * function (left, upper, round, min, sum, concat, unknown ones...) can return all or part
     * of its input, so its result counts as a copy.
     */
    const TRANSFORMING_FUNCTIONS = array(
        'datediff', 'year', 'month', 'day', 'length', 'find',
        'contains', 'not_contains', 'starts_with', 'ends_with',
        'isnumber', 'isinteger', 'isblankormissingcode',
    );

    /** datediff() units precise enough to give a date back when the other date is visible. */
    const COARSE_DATEDIFF_UNITS = array('y', 'M');

    /** Shortest known value masked by maskKnownValues() (shorter ones would hit ordinary words). */
    const MIN_KNOWN_VALUE_LENGTH = 3;

    // =====================================================================
    // Which fields are masked
    // =====================================================================

    /**
     * Fields marked as Identifiers, except the record ID field (record IDs appear in URLs
     * and every record list, so they're only warned about) and descriptive fields.
     * @param array $metadata field => attributes, as REDCap's $Proj->metadata
     */
    public static function identifierFields(array $metadata, string $recordIdField): array {
        $out = array();
        foreach ($metadata as $field => $attr) {
            if ($field === $recordIdField) continue;
            if (($attr['field_phi'] ?? '') !== '1') continue;
            if (($attr['element_type'] ?? '') === 'descriptive') continue;
            $out[] = (string) $field;
        }
        return $out;
    }

    /**
     * Fields whose value can be a copy (all or part) of a masked field, so they're masked
     * too: they would show, and on save overwrite, the hidden value. See copySources():
     * a calc or @CALCTEXT that only transforms a masked field (an age from a date of birth)
     * isn't a copy. Followed through chains (a calc of a calc of a name). Fields already
     * masked aren't returned again.
     */
    public static function derivedFields(array $metadata, array $masked): array {
        $isMasked = array_fill_keys($masked, true);
        $copies = array();
        foreach ($metadata as $field => $attr) {
            $sources = self::copySources($attr);
            if ($sources !== null && !empty($sources['copied'])) $copies[$field] = $sources['copied'];
        }
        $derived = array();
        do {
            $added = false;
            foreach ($copies as $field => $list) {
                if (isset($isMasked[$field])) continue;
                foreach ($list as $ref) {
                    if (isset($isMasked[$ref])) {
                        $isMasked[$field] = true;
                        $derived[] = (string) $field;
                        $added = true;
                        break;
                    }
                }
            }
        } while ($added);
        return $derived;
    }

    /**
     * Fields that aren't masked but are calculated from masked fields (the calculation
     * transforms them, e.g. an age from a date of birth), so masked users see them.
     * @return array field => array('from' => masked fields used, 'precise' => true when a
     *         masked field is in a datediff() in days, hours, minutes or seconds, which gives
     *         the date back if the other date is visible)
     */
    public static function transformedFields(array $metadata, array $masked): array {
        $isMasked = array_fill_keys($masked, true);
        $out = array();
        foreach ($metadata as $field => $attr) {
            if (isset($isMasked[$field])) continue;
            $sources = self::copySources($attr);
            if ($sources === null) continue;
            $from = array_values(array_filter($sources['all'], function ($f) use ($isMasked) { return isset($isMasked[$f]); }));
            if (empty($from)) continue;
            $precise = array_filter($sources['precise'], function ($f) use ($isMasked) { return isset($isMasked[$f]); });
            $out[(string) $field] = array('from' => $from, 'precise' => !empty($precise));
        }
        return $out;
    }

    /**
     * The fields a field's value is calculated or copied from, or null if it has no
     * calculation and none of @CALCTEXT, @CALCDATE, @DEFAULT, @SETVALUE.
     *  - calc equation and @CALCTEXT(...): analysed by analyseExpression();
     *  - @CALCDATE(...): every field counts as copied (a date shifted by a known amount can
     *    be shifted back);
     *  - @DEFAULT='...' and @SETVALUE='...': piped text, so every field counts as copied.
     * A tag that can't be read (no closing bracket or quote) counts everything after it as
     * copied, so a malformed annotation errs towards masking.
     * @return array|null array('copied' => [...], 'all' => [...], 'precise' => [...])
     */
    public static function copySources(array $attr): ?array {
        $parts = array();
        if (($attr['element_type'] ?? '') === 'calc') $parts[] = self::analyseExpression((string) ($attr['element_enum'] ?? ''));

        $annotation = (string) ($attr['misc'] ?? '');
        $offset = 0;
        while (preg_match('/@(CALCTEXT|CALCDATE|DEFAULT|SETVALUE)\b/i', $annotation, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $tag = strtoupper($m[1][0]);
            $after = $m[0][1] + strlen($m[0][0]);
            $offset = $after;
            if ($tag === 'CALCTEXT' || $tag === 'CALCDATE') {
                if (!preg_match('/\G\s*\(/', $annotation, $open, 0, $after)) continue;   // tag named in text, not used
                $start = $after + strlen($open[0]);
                $end = self::closingBracket($annotation, $start);
                $inner = $end === null ? substr($annotation, $start) : substr($annotation, $start, $end - $start);
                if ($tag === 'CALCTEXT' && $end !== null) {
                    $parts[] = self::analyseExpression($inner);
                } else {
                    $refs = self::fieldReferences($inner);
                    $parts[] = array('copied' => $refs, 'all' => $refs, 'precise' => array());
                }
                if ($end === null) break;
                $offset = $end + 1;
            } else {
                if (!preg_match('/\G\s*=\s*([\'"])/', $annotation, $open, 0, $after)) continue;
                $start = $after + strlen($open[0]);
                $end = strpos($annotation, $open[1], $start);
                $inner = $end === false ? substr($annotation, $start) : substr($annotation, $start, $end - $start);
                $refs = self::fieldReferences($inner);
                $parts[] = array('copied' => $refs, 'all' => $refs, 'precise' => array());
                if ($end === false) break;
                $offset = $end + 1;
            }
        }
        if (empty($parts)) return null;

        $out = array('copied' => array(), 'all' => array(), 'precise' => array());
        foreach ($parts as $part) {
            foreach ($out as $key => $list) $out[$key] = array_merge($list, $part[$key]);
        }
        foreach ($out as $key => $list) $out[$key] = array_values(array_unique($list));
        return $out;
    }

    /** Position of the ')' closing a bracket opened just before $start, skipping quoted text; null if none. */
    protected static function closingBracket(string $text, int $start): ?int {
        $depth = 1;
        $len = strlen($text);
        for ($i = $start; $i < $len; $i++) {
            $c = $text[$i];
            if ($c === '"' || $c === "'") {
                $i = self::closingQuote($text, $i);
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                if (--$depth === 0) return $i;
            }
        }
        return null;
    }

    /** Position of the quote closing the one at $start (a backslash escapes the next character), or the end of the text. */
    protected static function closingQuote(string $text, int $start): int {
        $quote = $text[$start];
        $len = strlen($text);
        for ($i = $start + 1; $i < $len; $i++) {
            if ($text[$i] === '\\') { $i++; continue; }
            if ($text[$i] === $quote) return $i;
        }
        return $len - 1;
    }

    /**
     * Which fields in a calculation can reach its result unchanged (all or part of them).
     * Walks the expression once, keeping a stack of open brackets. Each bracket is a
     * function call or a plain group, and each argument collects the fields in it:
     *  - an argument with a comparison or and/or/not in it gives true/false, not a value,
     *    so its fields are dropped;
     *  - fields inside a TRANSFORMING_FUNCTIONS call, or in an if() condition, are dropped;
     *  - anything else (if() results, concat parts, other functions, arithmetic) is passed
     *    up to the enclosing argument.
     * What reaches the top is 'copied'. A field written inside quotes also counts as copied
     * (piping), and so does everything if the brackets don't balance.
     * @return array array('copied' => fields that can reach the result,
     *               'all' => every field referred to,
     *               'precise' => fields in a datediff() whose unit isn't years or months)
     */
    public static function analyseExpression(string $expr): array {
        $len = strlen($expr);
        $all = array();
        $precise = array();
        // A frame: function name ('' for the top level or a plain group), argument number,
        // where each argument starts, fields that can pass up from the current argument
        // ('cands'), whether that argument is true/false ('bool'), fields passing up out of
        // finished arguments ('out'), and every field inside ('refs').
        $newFrame = function (string $name, int $start) {
            return array('name' => $name, 'arg' => 0, 'starts' => array($start), 'cands' => array(), 'bool' => false, 'out' => array(), 'refs' => array());
        };
        $endArgument = function (array &$frame) {
            $name = $frame['name'];
            $passes = !$frame['bool']
                && !in_array($name, self::TRANSFORMING_FUNCTIONS, true)
                && !($name === 'if' && $frame['arg'] === 0);
            if ($passes) $frame['out'] = array_merge($frame['out'], $frame['cands']);
            $frame['cands'] = array();
            $frame['bool'] = false;
        };
        $stack = array($newFrame('', 0));

        for ($i = 0; $i < $len; $i++) {
            $c = $expr[$i];
            $top = count($stack) - 1;
            if ($c === '"' || $c === "'") {
                $end = self::closingQuote($expr, $i);
                $literal = substr($expr, $i, $end - $i + 1);
                if (strpos($literal, '[') !== false) {
                    foreach (self::fieldReferences($literal) as $f) {
                        $all[] = $f;
                        $stack[$top]['cands'][] = $f;
                        $stack[$top]['refs'][] = $f;
                    }
                }
                $i = $end;
            } elseif ($c === '[') {
                $end = strpos($expr, ']', $i);
                if ($end === false) break;
                if (preg_match('/^([a-z][a-z0-9_]*)/', substr($expr, $i + 1, $end - $i - 1), $m)) {
                    $all[] = $m[1];
                    $stack[$top]['cands'][] = $m[1];
                    $stack[$top]['refs'][] = $m[1];
                }
                $i = $end;
            } elseif ($c === '(') {
                // function name: the word just before the bracket (spaces allowed)
                $j = $i - 1;
                while ($j >= 0 && ($expr[$j] === ' ' || $expr[$j] === "\t")) $j--;
                $k = $j;
                while ($k >= 0 && (ctype_alnum($expr[$k]) || $expr[$k] === '_')) $k--;
                $name = strtolower(substr($expr, $k + 1, $j - $k));
                if (in_array($name, array('and', 'or', 'not'), true)) $name = '';
                $stack[] = $newFrame($name, $i + 1);
            } elseif ($c === ',') {
                $endArgument($stack[$top]);
                $stack[$top]['arg']++;
                $stack[$top]['starts'][] = $i + 1;
            } elseif ($c === ')') {
                if ($top === 0) continue;   // stray bracket
                $endArgument($stack[$top]);
                $frame = array_pop($stack);
                if ($frame['name'] === 'datediff') {
                    $unitStart = $frame['starts'][2] ?? null;
                    $unitEnd = isset($frame['starts'][3]) ? $frame['starts'][3] - 1 : $i;
                    $unit = $unitStart === null ? '' : trim(substr($expr, $unitStart, $unitEnd - $unitStart), " \t\r\n'\"");
                    if (!in_array($unit, self::COARSE_DATEDIFF_UNITS, true)) $precise = array_merge($precise, $frame['refs']);
                }
                $stack[$top - 1]['cands'] = array_merge($stack[$top - 1]['cands'], $frame['out']);
                $stack[$top - 1]['refs'] = array_merge($stack[$top - 1]['refs'], $frame['refs']);
            } elseif ($c === '=' || $c === '<' || $c === '>' || $c === '!') {
                $stack[$top]['bool'] = true;
            } elseif (ctype_alpha($c) && ($i === 0 || !(ctype_alnum($expr[$i - 1]) || $expr[$i - 1] === '_'))) {
                // a word: and/or/not make the argument true/false; function names are read at '('
                $j = $i;
                while ($j < $len && (ctype_alnum($expr[$j]) || $expr[$j] === '_')) $j++;
                if (in_array(strtolower(substr($expr, $i, $j - $i)), array('and', 'or', 'not'), true)) $stack[$top]['bool'] = true;
                $i = $j - 1;
            }
        }

        $all = array_values(array_unique($all));
        if (count($stack) > 1) {
            $copied = $all;   // brackets don't balance: count everything as copied
        } else {
            $endArgument($stack[0]);
            $copied = array_values(array_unique($stack[0]['out']));
        }
        return array('copied' => $copied, 'all' => $all, 'precise' => array_values(array_unique($precise)));
    }

    /**
     * A Custom Record Label (or other piped label) with each piped masked field, e.g.
     * [first_name], [baseline_arm_1][first_name] or [sex:label], replaced by the mask text.
     * Other piped fields stay. Brackets are taken out of the mask so it can't be piped.
     */
    public static function maskLabelRefs(string $label, array $fields, string $mask): string {
        if (empty($fields) || strpos($label, '[') === false) return $label;
        $alt = implode('|', array_map(function ($f) { return preg_quote($f, '/'); }, $fields));
        $plain = str_replace(array('[', ']'), array('(', ')'), $mask);
        return (string) preg_replace(
            '/(?:\[[a-z0-9_-]+\])?\[(?:'.$alt.')(?::[^\]]*)?(?:\([^)\]]*\))?\]/',
            str_replace(array('\\', '$'), array('\\\\', '\\$'), $plain),
            $label
        );
    }

    /**
     * REDCap's repeating forms list (event_id => 'WHOLE' for a repeating event, or
     * form => custom repeating instance label) with masked fields in the labels masked.
     */
    public static function maskRepeatLabels(array $repeating, array $fields, string $mask): array {
        foreach ($repeating as $eventId => $forms) {
            if (!is_array($forms)) continue;
            foreach ($forms as $form => $label) {
                if (is_string($label) && $label !== '') $repeating[$eventId][$form] = self::maskLabelRefs($label, $fields, $mask);
            }
        }
        return $repeating;
    }

    /** Field names in [field] or [event_name][field] references (event names are harmless extras). */
    public static function fieldReferences(string $text): array {
        preg_match_all('/\[([a-z][a-z0-9_]*)(?::[a-z0-9_:-]*)?(?:\([a-z0-9_]*\))?\]/', $text, $m);
        return array_values(array_unique($m[1]));
    }

    // =====================================================================
    // Data entry form
    // =====================================================================

    /**
     * Rewrite a data entry form page so the masked fields' values aren't in it.
     * Each field's row (<tr id='field-tr' ...> up to the next field row) has:
     *  - text inputs and hidden inputs named after the field: value set to $placeholder if
     *    it had a value, '' if not (so branching like [email] <> '' still behaves);
     *  - radio, checkbox and yes/no inputs: unticked, their hidden values emptied;
     *  - <textarea> and <select>: emptied / nothing selected;
     *  - the missing-data-code copy (<div class='MDLabel' code='...'>): emptied;
     *  - file and signature links (file_download.php, image_view.php) and file names: removed;
     *  - the field comment / data query icon (dataResPopup): removed.
     * js/identifier-masking.js then shows the mask text in place of the controls.
     */
    public static function maskFormHtml(string $html, array $fields, string $placeholder): string {
        foreach ($fields as $field) {
            $start = self::findRowStart($html, $field);
            if ($start === null) continue;
            $end = self::findRowEnd($html, $start);
            $row = substr($html, $start, $end - $start);
            $html = substr($html, 0, $start).self::maskFormRow($row, $field, $placeholder).substr($html, $end);
        }
        return $html;
    }

    /**
     * Offset of the field's row, <tr ... id='field-tr' ...>, or null. Other attributes can
     * come before the id (e.g. class='@CALCTEXT' on @CALCTEXT fields).
     */
    protected static function findRowStart(string $html, string $field): ?int {
        $f = preg_quote($field, '/');
        if (!preg_match('/<tr\b[^>]*?\sid=([\'"])'.$f.'-tr\1/i', $html, $m, PREG_OFFSET_CAPTURE)) return null;
        return (int) $m[0][1];
    }

    /** Offset where the next field row starts (or the end of the page). */
    protected static function findRowEnd(string $html, int $start): int {
        if (preg_match('/<tr\b[^>]*?\sid=([\'"])[a-z0-9_]+-tr\1/i', $html, $m, PREG_OFFSET_CAPTURE, $start + 3)) {
            return (int) $m[0][1];
        }
        return strlen($html);
    }

    protected static function maskFormRow(string $row, string $field, string $placeholder): string {
        $ph = htmlspecialchars($placeholder, ENT_QUOTES);
        $f = preg_quote($field, '/');

        // <input> tags belonging to the field
        $row = preg_replace_callback('/<input\b[^>]*>/is', function ($m) use ($field, $ph) {
            $tag = $m[0];
            // The text box of a dropdown shown as an autocomplete holds the chosen label.
            if (self::attr($tag, 'id') === 'rc-ac-input_'.$field) return self::setAttr($tag, 'value', '');
            $name = self::attr($tag, 'name');
            if ($name === null) return $tag;
            if ($name === $field) {
                $type = strtolower((string) self::attr($tag, 'type'));
                $value = self::attr($tag, 'value');
                if ($type === 'radio' || $type === 'checkbox') return self::removeChecked($tag);
                $new = ($value === null || $value === '') ? '' : $ph;
                // A file or signature field's hidden input holds the document ID.
                $tag = self::setAttr($tag, 'value', $new);
                // Calculated fields keep the saved value in sv='...' too.
                if (self::attr($tag, 'sv') !== null) $tag = self::setAttr($tag, 'sv', $new);
                return $tag;
            }
            if ($name === $field.'___radio' || strpos($name, '__chk__'.$field.'_RC_') === 0) {
                $tag = self::removeChecked($tag);
                if (strpos($name, '__chk__') === 0 && strtolower((string) self::attr($tag, 'type')) === 'hidden') {
                    $tag = self::setAttr($tag, 'value', '');
                }
                return $tag;
            }
            return $tag;
        }, $row);

        // <textarea name='field'>value</textarea>
        $row = preg_replace_callback('/(<textarea\b[^>]*\bname=([\'"])'.$f.'\2[^>]*>)(.*?)(<\/textarea>)/is', function ($m) use ($ph) {
            return $m[1].(trim($m[3]) === '' ? '' : $ph).$m[4];
        }, $row);

        // <select name='field'>: nothing selected
        $row = preg_replace_callback('/(<select\b[^>]*\bname=([\'"])'.$f.'\2[^>]*>)(.*?)(<\/select>)/is', function ($m) {
            $options = preg_replace('/\sselected(?:=([\'"])selected\1|=selected)?(?=[\s>\/])/i', '', $m[3]);
            return $m[1].$options.$m[4];
        }, $row);

        // Missing data code copy of the value
        $row = preg_replace_callback('/<div\b[^>]*\bclass=([\'"])MDLabel\1[^>]*>/i', function ($m) {
            return self::setAttr(self::setAttr($m[0], 'code', ''), 'label', '');
        }, $row);

        // File and signature links, image previews, and the file name shown in the link
        $row = preg_replace('/\b(href|src)=([\'"])[^\'"]*(?:file_download|image_view)\.php[^\'"]*\2/i', '$1=$2$2', $row);
        $row = preg_replace('/(<a\b[^>]*\bclass=([\'"])[^\'"]*filedownloadlink[^\'"]*\2[^>]*>)(.*?)(<\/a>)/is', '$1$4', $row);

        // Field comment / data query icon (its comments can repeat the value)
        $row = preg_replace('/<a\b[^>]*dataResPopup\([^>]*>.*?<\/a>/is', '', $row);

        return $row;
    }

    /** The value of an attribute in one HTML tag (single, double or no quotes), or null. */
    public static function attr(string $tag, string $name): ?string {
        $n = preg_quote($name, '/');
        if (preg_match('/\s'.$n.'\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m)) {
            if (isset($m[3]) && $m[3] !== '') return $m[3];
            if (isset($m[2]) && $m[2] !== '') return $m[2];
            return $m[1] ?? '';
        }
        return null;
    }

    /** Set (or add) an attribute in one HTML tag; $value must already be HTML-escaped. */
    public static function setAttr(string $tag, string $name, string $value): string {
        $n = preg_quote($name, '/');
        $count = 0;
        $tag = preg_replace('/(\s'.$n.'\s*=\s*)(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '${1}\''.str_replace(array('\\', '$'), array('\\\\', '\\$'), $value).'\'', $tag, 1, $count);
        if ($count === 0) {
            $tag = preg_replace('/^(<\w+)/', '$1 '.$name.'=\''.str_replace(array('\\', '$'), array('\\\\', '\\$'), $value).'\'', $tag, 1);
        }
        return $tag;
    }

    protected static function removeChecked(string $tag): string {
        return preg_replace('/\schecked(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?(?=[\s>\/])/i', '', $tag);
    }

    /**
     * Piped values: REDCap writes them as <span class="piping_receiver piperec-EVENT-FIELD">.
     * The span's content is replaced with the mask text (on forms, the Record Home Page and
     * anywhere else labels are piped while a user is logged in).
     */
    public static function maskPiping(string $html, array $fields, string $mask): string {
        if (empty($fields) || stripos($html, 'piperec-') === false) return $html;
        $alt = implode('|', array_map(function ($f) { return preg_quote($f, '/'); }, $fields));
        $m = htmlspecialchars($mask, ENT_QUOTES);
        return preg_replace(
            '/(<span\b[^>]*\bclass=([\'"])[^\'"]*\bpiperec-\d+-(?:'.$alt.')(?=[\s\'"]|-)[^\'"]*\2[^>]*>)(.*?)(<\/span>)/is',
            '${1}'.str_replace('$', '\\$', $m).'$4',
            $html
        );
    }

    // =====================================================================
    // Saving
    // =====================================================================

    /**
     * Remove masked fields from a data entry save, so a masked user's save never changes
     * them (they're read-only for that user, and the page only had placeholders). Also
     * removes them from the "empty-required-field" list, which REDCap otherwise turns into
     * blank values (DataEntry::addEmptyRequiredFieldsToPost).
     * @return array the fields that were removed (for testing)
     */
    public static function stripPost(array &$post, array $fields): array {
        $removed = array();
        $isMasked = array_fill_keys($fields, true);
        foreach (array_keys($post) as $key) {
            $key = (string) $key;
            $field = null;
            if (isset($isMasked[$key])) {
                $field = $key;
            } elseif (substr($key, -8) === '___radio' && isset($isMasked[substr($key, 0, -8)])) {
                $field = substr($key, 0, -8);
            } elseif (strpos($key, '__chk__') === 0 && ($p = strrpos($key, '_RC_')) !== false && isset($isMasked[substr($key, 7, $p - 7)])) {
                $field = substr($key, 7, $p - 7);
            }
            if ($field !== null) {
                unset($post[$key]);
                $removed[$field] = true;
            }
        }
        if (isset($post['empty-required-field']) && is_array($post['empty-required-field'])) {
            $post['empty-required-field'] = array_values(array_filter($post['empty-required-field'], function ($f) use ($isMasked) {
                return !isset($isMasked[(string) $f]);
            }));
        }
        return array_keys($removed);
    }

    // =====================================================================
    // Reports
    // =====================================================================

    /**
     * Stats & Charts page: each field's descriptive statistics (<div id="stats-field">, with
     * min, max and the lowest and highest values) are replaced by the mask text, and its
     * plot area and Refresh link are hidden (the plots themselves are refused on the server).
     */
    public static function maskStatsHtml(string $html, array $fields, string $mask): string {
        $hide = array();
        foreach ($fields as $field) {
            $f = preg_quote($field, '/');
            if (preg_match('/<div\b[^>]*\bid=([\'"])stats-'.$f.'\1[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
                $innerStart = $m[0][1] + strlen($m[0][0]);
                $innerEnd = self::matchingCloseDiv($html, $innerStart);
                if ($innerEnd !== null) {
                    $html = substr($html, 0, $innerStart)
                        .'<span class="idm-masked" style="color:#777;">'.htmlspecialchars($mask, ENT_QUOTES)
                        .' (identifier field: hidden for your user rights)</span>'
                        .substr($html, $innerEnd);
                }
            }
            foreach (array('plot-', 'refresh-link-', 'chart-select-', 'plot-download-btn-') as $prefix) $hide[] = '#'.$prefix.$field;
        }
        if (empty($hide)) return $html;
        $style = '<style id="idm-stats-style">'.implode(',', $hide).'{display:none !important;}</style>';
        $pos = stripos($html, '</head>');
        return $pos === false ? $style.$html : substr($html, 0, $pos).$style.substr($html, $pos);
    }

    /** Offset of the </div> that closes a <div> whose content starts at $from, or null. */
    protected static function matchingCloseDiv(string $html, int $from): ?int {
        $depth = 1;
        $offset = $from;
        while (preg_match('/<(\/?)div\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $depth += ($m[1][0] === '/') ? -1 : 1;
            if ($depth === 0) return (int) $m[0][1];
            $offset = $m[0][1] + strlen($m[0][0]);
        }
        return null;
    }

    /**
     * Mask whole columns of a report table (<table id='report_table'>). A column is masked
     * when its header's variable name (<div class="rpthdr">) is a masked field, or a
     * checkbox option of one (field___code). Filters and sorting still run on the server
     * with the real values; only what's shown changes.
     */
    public static function maskReportHtml(string $html, array $fields, string $mask): string {
        if (!preg_match('/<table\b[^>]*\bid=([\'"])report_table\1/i', $html, $tm, PREG_OFFSET_CAPTURE)) return $html;
        $tableStart = (int) $tm[0][1];
        $theadEnd = stripos($html, '</thead>', $tableStart);
        if ($theadEnd === false) return $html;
        $thead = substr($html, $tableStart, $theadEnd - $tableStart);

        preg_match_all('/<th\b[^>]*>(.*?)<\/th>/is', $thead, $ths);
        $maskCols = array();
        $isMasked = array_fill_keys($fields, true);
        foreach ($ths[1] as $i => $th) {
            if (!preg_match('/<div\b[^>]*class=([\'"])rpthdr\1[^>]*>(.*?)<\/div>/is', $th, $vm)) continue;
            $var = trim(html_entity_decode(strip_tags($vm[2]), ENT_QUOTES));
            $base = preg_replace('/___.+$/', '', $var);
            if (isset($isMasked[$var]) || isset($isMasked[$base])) $maskCols[$i] = true;
        }
        if (empty($maskCols)) return $html;

        $tableEnd = stripos($html, '</table>', $theadEnd);
        if ($tableEnd === false) $tableEnd = strlen($html);
        $body = substr($html, $theadEnd, $tableEnd - $theadEnd);
        $cell = '<td class="idm-masked">'.htmlspecialchars($mask, ENT_QUOTES).'</td>';
        $body = preg_replace_callback('/(<tr\b[^>]*>)(.*?)(<\/tr>)/is', function ($rm) use ($maskCols, $cell) {
            $i = -1;
            $cells = preg_replace_callback('/<td\b[^>]*>.*?<\/td>/is', function ($cm) use (&$i, $maskCols, $cell) {
                $i++;
                return isset($maskCols[$i]) ? $cell : $cm[0];
            }, $rm[2]);
            return $rm[1].$cells.$rm[3];
        }, $body);
        return substr($html, 0, $theadEnd).$body.substr($html, $tableEnd);
    }

    // =====================================================================
    // Logging
    // =====================================================================

    /**
     * Mask values in Logging's "List of Data Changes" text: field = 'value' becomes
     * field = '***', and a checkbox's field(code) = checked becomes field = '***' (the
     * code would show which option was chosen). Works on the Logging page (quotes written
     * as &#039;, lines ending ,<br />) and on its CSV export (plain quotes, lines ending ,\n).
     */
    public static function maskLogText(string $text, array $fields, string $mask): string {
        if (empty($fields)) return $text;
        $alt = implode('|', array_map(function ($f) { return preg_quote($f, '/'); }, $fields));
        $q = '(?:&#039;|&#39;|\')';
        $mEsc = htmlspecialchars($mask, ENT_QUOTES);
        $isHtml = (strpos($text, '&#039;') !== false || strpos($text, '<br') !== false);
        $m = $isHtml ? $mEsc : $mask;
        $quote = $isHtml ? '&#039;' : "'";
        // field = 'value' (value runs to the quote that ends the line or the cell)
        $text = preg_replace_callback(
            '/(?<![a-z0-9_])('.$alt.') = '.$q.'(.*?)'.$q.'(?=,\s*<br|,\s*\r?\n|\s*<\/td>|\s*"|\s*$|,\s*$)/ism',
            function ($mm) use ($m, $quote) { return $mm[1].' = '.$quote.$m.$quote; },
            $text
        );
        // field(code) = checked / unchecked
        $text = preg_replace_callback(
            '/(?<![a-z0-9_])('.$alt.')\([^)\s]*\) = (?:checked|unchecked)/i',
            function ($mm) use ($m, $quote) { return $mm[1].' = '.$quote.$m.$quote; },
            $text
        );
        return $text;
    }

    /**
     * Mask the text of field comments and data queries on masked fields in Logging. REDCap
     * writes them as "(Record: 3, Field: first_name, Comment: "...")", with an event and a
     * data quality rule sometimes between the field and the comment. On the Logging page
     * the quotes are written as &quot;; in its CSV export they're doubled ("").
     * $fieldLabel and $commentLabel are REDCap's words for them in the project's language,
     * e.g. "Field:" and "Comment:".
     */
    public static function maskCommentLog(string $text, array $fields, string $mask, string $fieldLabel = 'Field:', string $commentLabel = 'Comment:'): string {
        if (empty($fields) || strpos($text, $commentLabel) === false) return $text;
        $alt = implode('|', array_map(function ($f) { return preg_quote($f, '/'); }, $fields));
        $pattern = '/('.preg_quote($fieldLabel, '/').' (?:'.$alt.'))((?:,[^\r\n<]*?)?, '.preg_quote($commentLabel, '/').' )'
            .'(&quot;|&#0?34;|"")(.*?)\3\)(?=\s*<|"(?:,|\r?\n|$)|\s*$)/s';
        $out = preg_replace_callback($pattern, function ($mm) use ($mask) {
            // Page: the mask as HTML; CSV: inside a quoted cell, so any " is doubled
            $m = $mm[3] === '""' ? str_replace('"', '""', $mask) : htmlspecialchars($mask, ENT_QUOTES);
            return $mm[1].$mm[2].$mm[3].$m.$mm[3].')';
        }, $text);
        return is_string($out) ? $out : $text;
    }

    // =====================================================================
    // Record search (Add/Edit Records)
    // =====================================================================

    /**
     * The record a search result points to. REDCap 17.x sends the value as JSON
     * ({"record":"1",...}); older versions as "record|form|event|..." with the record last.
     */
    public static function searchResultRecord(string $value): string {
        $json = json_decode($value, true);
        if (is_array($json) && isset($json['record']) && is_scalar($json['record'])) return (string) $json['record'];
        $parts = explode('|', $value);
        return (string) end($parts);
    }

    /**
     * The text a search result matched, from its label: "<b>&quot;Alex Example&quot;</b> in
     * Record ID 1" gives Alex Example. Null if the label isn't in that form.
     */
    public static function searchResultText(string $label): ?string {
        $plain = html_entity_decode(strip_tags($label), ENT_QUOTES);
        if (!preg_match('/^\s*"(.*)"\s+in\s/su', $plain, $m)) return null;
        $text = trim($m[1]);
        // Long values are shortened with an ellipsis; match on the part shown
        return preg_replace('/(\.\.\.|\x{2026})$/u', '', $text);
    }

    /**
     * Keep a search result only if what it matched isn't (part of) a masked value of that
     * record. $maskedValues: record => list of masked field values (as stored; dates are
     * also compared as shown, D-M-Y and M-D-Y).
     */
    public static function keepSearchResult(?string $matched, string $record, array $maskedValues): bool {
        if ($matched === null || $matched === '') return false;
        foreach ($maskedValues[$record] ?? array() as $value) {
            foreach (self::displayVariants((string) $value) as $shown) {
                if ($shown !== '' && mb_stripos($shown, $matched) !== false) return false;
            }
        }
        return true;
    }

    // =====================================================================
    // Known values (participant emails, alert recipients, other pages)
    // =====================================================================

    /**
     * Replace known values (e.g. every participant email) with the mask text, in the
     * page's text only, not inside tags or scripts, so the page still works. Email
     * addresses are also replaced inside attributes (mailto: links, title text).
     * Values shorter than MIN_KNOWN_VALUE_LENGTH are skipped, and a value is only
     * replaced where it isn't part of a longer word.
     * With $leaveControls (data entry pages), form controls are left exactly as they are
     * (input/select/option tags and textarea content), so saving the form can't write the
     * mask text over another field's data.
     */
    public static function maskKnownValues(string $html, array $values, string $mask, bool $leaveControls = false): string {
        list($emails, $others) = self::knownValueLists($values);
        if (empty($emails) && empty($others)) return $html;
        $m = htmlspecialchars($mask, ENT_QUOTES);

        // In page text the mask is grey, like on forms; inside elements that can only hold
        // plain text (<option>, <textarea>, <title>) it's the plain mask text.
        $grey = '<span class="idm-masked" style="color:#999;">'.$m.'</span>';
        $plainOnly = false;
        $parts = preg_split('/(<script\b.*?<\/script>|<style\b.*?<\/style>|<[^>]*>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) return $html;
        foreach ($parts as $i => $part) {
            if ($part === '') continue;
            if ($part[0] === '<') {
                if (preg_match('/^<(\/?)(option|textarea|title)\b/i', $part, $t)) $plainOnly = ($t[1] === '');
                // Form controls keep their values: changing one would be saved over the data.
                if ($leaveControls && preg_match('/^<(input|select|option|textarea|button)\b/i', $part)) continue;
                if (!empty($emails) && !preg_match('/^<(script|style)\b/i', $part)) {
                    $parts[$i] = self::replaceValues($part, $emails, $m);
                }
                continue;
            }
            if ($plainOnly && $leaveControls) continue;
            // Emails in any case; other values only as entered (a surname such as "Example"
            // shouldn't hide the word "example" in REDCap's own text).
            // A marker first, so the second pass can't match inside the inserted mask.
            $text = self::replaceValues($part, $emails, "\x00");
            $text = self::replaceValues($text, $others, "\x00", false);
            $parts[$i] = str_replace("\x00", $plainOnly ? $m : $grey, $text);
        }
        return implode('', $parts);
    }

    /** maskKnownValues() for plain text such as a CSV download: the plain mask text, no HTML. */
    public static function maskKnownText(string $text, array $values, string $mask): string {
        list($emails, $others) = self::knownValueLists($values);
        if (empty($emails) && empty($others)) return $text;
        $text = self::replaceValues($text, $emails, "\x00");
        $text = self::replaceValues($text, $others, "\x00", false);
        return str_replace("\x00", $mask, $text);
    }

    /**
     * The values to look for, longest first, as array(emails, others): blanks and values
     * shorter than MIN_KNOWN_VALUE_LENGTH dropped, and each value also as HTML-escaped.
     */
    protected static function knownValueLists(array $values): array {
        $list = array();
        foreach ($values as $v) {
            $v = trim((string) $v);
            if (mb_strlen($v, 'UTF-8') < self::MIN_KNOWN_VALUE_LENGTH) continue;
            $list[$v] = true;
            $esc = htmlspecialchars($v, ENT_QUOTES);
            if ($esc !== $v) $list[$esc] = true;
        }
        $list = array_keys($list);
        usort($list, function ($a, $b) { return strlen($b) - strlen($a); });
        $emails = array_values(array_filter($list, function ($v) { return strpos($v, '@') !== false; }));
        $others = array_values(array_filter($list, function ($v) { return strpos($v, '@') === false; }));
        return array($emails, $others);
    }

    // =====================================================================
    // Sent messages in Logging
    // =====================================================================

    /** Text that marks a Logging entry handled by maskSentMessages() (to skip pages without one). */
    const SENT_MESSAGE_MARKERS = array('Alert #', 'From: ', 'Recipients: ');

    /**
     * Mask the messages REDCap writes to Logging (page and CSV export) when it sends them
     * (read from REDCap 17.5.0). On the page quotes are &#039; and lines end with <br />;
     * the CSV export puts each entry on one line.
     *  - "Send alert":
     *      Alert #1 (A-8993), From: 'sender', To: 'a@b.org; c@d.org', Subject: '...', Message: '...'
     *    (SMS and voice alerts: To: '+61 412 345 678', Message: '...').
     *    To: every address or phone number is masked unless it's typed into one of the
     *    project's alerts ($keep: staff addresses). Participant addresses come from fields,
     *    so they're masked even if the participant's address has changed since.
     *  - "Send survey confirmation email to participant":
     *      From: 'sender', To: [undisclosed email address], Subject: '...'
     *  - Subjects and messages: the masked fields' current values ($values) piped into them.
     *    (A value changed since the message was sent isn't known, so isn't found.)
     *  - "Send public survey invitation to participants" (SMS): Recipients: 0412..., 0498...
     *    are phone numbers typed in for participants, so all are masked.
     * Survey invitations themselves are logged by ID only (email_id = 12, survey_id = ...).
     * Other Logging entries aren't touched here (maskLogText() handles data changes).
     */
    public static function maskSentMessages(string $text, array $values, array $keep, string $mask): string {
        $isHtml = (strpos($text, '&#039;') !== false || strpos($text, '<br') !== false);
        $m = $isHtml ? htmlspecialchars($mask, ENT_QUOTES) : $mask;
        // An entry runs to the end of its table cell (page) or its CSV field (a " followed
        // by a comma or the end of the line).
        $text = (string) preg_replace_callback(
            '/(?:Alert #\d+ \(A-\d+\),|\bFrom: (?:&#039;|&#39;|\')).*?(?=<\/td>|"(?:,|\r?\n|$)|\z)/s',
            function ($mm) use ($values, $keep, $mask, $isHtml) {
                $entry = self::maskAlertRecipients($mm[0], $keep, $mask, $isHtml);
                return $isHtml ? self::maskKnownValues($entry, $values, $mask) : self::maskKnownText($entry, $values, $mask);
            },
            $text
        );
        return (string) preg_replace_callback(
            '/(\bRecipients: )([^<"\r\n]*)/',
            function ($mm) use ($m) {
                $items = array_map(function ($item) use ($m) { return trim($item) === '' ? $item : $m; }, explode(',', $mm[2]));
                return $mm[1].implode(', ', $items);
            },
            $text
        );
    }

    /** The To: list in one sent-alert entry, with each address not in $keep masked. */
    protected static function maskAlertRecipients(string $entry, array $keep, string $mask, bool $isHtml): string {
        $m = $isHtml ? htmlspecialchars($mask, ENT_QUOTES) : $mask;
        return (string) preg_replace_callback(
            // the list ends at the quote before the next item ("Subject: ") or the entry's end;
            // the CSV export puts the whole entry on one line
            '/(\bTo: )(&#039;|&#39;|\')(.*?)\2(?=,\s*(?:<br\s*\/?>\s*)?[A-Z][A-Za-z-]*: |\s*<\/td>|\s*$)/s',
            function ($mm) use ($keep, $m) {
                $list = explode(';', $mm[3]);
                foreach ($list as $i => $item) {
                    $address = trim(html_entity_decode(strip_tags($item), ENT_QUOTES));
                    if ($address === '') continue;
                    if (!self::isKeptAddress($address, $keep)) $list[$i] = ($i > 0 ? ' ' : '').$m;
                }
                return $mm[1].$mm[2].implode(';', $list).$mm[2];
            },
            $entry
        );
    }

    /**
     * Whether an address or phone number is one of $keep (staff): emails compared without
     * case, phone numbers by their last 8 digits (so +61 412 345 678 matches 0412345678).
     */
    public static function isKeptAddress(string $address, array $keep): bool {
        $address = trim($address);
        if (strpos($address, '@') !== false) {
            foreach ($keep as $k) if (strcasecmp(trim((string) $k), $address) === 0) return true;
            return false;
        }
        $digits = preg_replace('/\D/', '', $address);
        if (strlen($digits) < 6) return false;
        foreach ($keep as $k) {
            $kd = preg_replace('/\D/', '', (string) $k);
            if (strpos((string) $k, '@') === false && strlen($kd) >= 6 && substr($kd, -8) === substr($digits, -8)) return true;
        }
        return false;
    }

    // =====================================================================
    // Email Logging (EmailLoggingController)
    // =====================================================================

    /** The email's hash in a search result's link: onclick="viewEmailByHash(&#039;abc123&#039;);" (quotes escaped in 17.5.0). */
    const EMAIL_HASH_PATTERN = "/viewEmailByHash\\((?:'|&#0?39;)([A-Za-z0-9_-]+)(?:'|&#0?39;)\\)/";

    /**
     * The search words as REDCap's Email Logging search uses them (EmailLogging::search in
     * 17.5.0): lower case, commas and brackets removed, split on spaces, "or", "and" and
     * "a" left out. An email is found if any word is in any searched part.
     */
    public static function emailSearchTerms(string $term): array {
        $term = trim(strtolower(html_entity_decode($term, ENT_QUOTES)));
        $term = str_replace(array(',', ')', '('), '', $term);
        $out = array();
        foreach (explode(' ', $term) as $t) {
            $t = trim($t);
            if ($t === '' || in_array($t, array('or', 'and', 'a'), true)) continue;
            $out[] = $t;
        }
        return array_values(array_unique($out));
    }

    /**
     * Whether an Email Logging search result stays for a masked user: REDCap found the email
     * by searching its sender, recipients, subject and message ($target says which); it stays
     * only if a search word is still found once the hidden values are masked, so a search
     * for a participant's name or address finds nothing more than the masked view shows.
     * @param array $row the email's row from redcap_outgoing_email_sms_log
     */
    public static function keepEmailSearchResult(array $row, array $terms, string $target, array $values, array $keep, string $mask): bool {
        if (empty($terms)) return true;
        $parts = array();
        if (in_array($target, array('all', 'sender', 'sender_recipient'), true)) $parts[] = (string) ($row['sender'] ?? '');
        if (in_array($target, array('all', 'recipient', 'sender_recipient'), true)) {
            foreach (array('recipients', 'email_cc', 'email_bcc') as $k) $parts[] = self::maskAddressList((string) ($row[$k] ?? ''), $keep, $mask);
        }
        if (in_array($target, array('all', 'subject', 'subject_body'), true)) $parts[] = self::maskEmailText((string) ($row['email_subject'] ?? ''), $values, $keep, $mask);
        if (in_array($target, array('all', 'body', 'subject_body'), true)) $parts[] = self::maskEmailText((string) ($row['message'] ?? ''), $values, $keep, $mask);
        foreach ($terms as $t) {
            foreach ($parts as $p) if (stripos($p, $t) !== false) return true;
        }
        return false;
    }

    /** Plain text with hidden values and every email address not in $keep masked. */
    protected static function maskEmailText(string $text, array $values, array $keep, string $mask): string {
        return self::maskKnownText(self::maskEmailAddresses($text, $keep, $mask), $values, $mask);
    }

    /**
     * A recipient list ("a@b.org; 0412 345 678, c@d.org") with every email address and phone
     * number not in $keep masked. Items that are neither are left as they are.
     */
    public static function maskAddressList(string $list, array $keep, string $mask): string {
        $parts = preg_split('/([;,])/', $list, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) return $list;
        foreach ($parts as $i => $part) {
            if ($part === ';' || $part === ',') continue;
            $address = trim(html_entity_decode($part, ENT_QUOTES));
            $isAddress = strpos($address, '@') !== false || strlen(preg_replace('/\D/', '', $address)) >= 6;
            if ($address === '' || !$isAddress || self::isKeptAddress($address, $keep)) continue;
            preg_match('/^\s*/', $part, $lead);
            $parts[$i] = $lead[0].$mask;
        }
        return implode('', $parts);
    }

    /** Every email address in $text not in $keep replaced by the mask text (also inside mailto: links). */
    public static function maskEmailAddresses(string $text, array $keep, string $mask): string {
        return (string) preg_replace_callback(
            '/[A-Za-z0-9._%+\'-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/',
            function ($m) use ($keep, $mask) { return self::isKeptAddress($m[0], $keep) ? $m[0] : $mask; },
            $text
        );
    }

    /**
     * Email Logging's search results table (EmailLoggingController:search) for a masked user:
     *  - rows whose email isn't in $keepHashes are removed (see keepEmailSearchResult()), the
     *    title gives the number left, and REDCap's "no emails" row is shown if none are;
     *  - REDCap's bold highlighting of the search words is removed (it could split a name so
     *    it isn't found);
     *  - recipients, addresses and hidden values in the preview text are masked.
     */
    public static function maskEmailSearchHtml(string $html, array $keepHashes, array $values, array $keep, string $mask,
                                               string $resultsWord, string $emptyText): string {
        $isKept = array_fill_keys($keepHashes, true);
        $kept = 0;
        $html = (string) preg_replace_callback('/<tr\b[^>]*>.*?<\/tr>/s', function ($m) use ($isKept, &$kept) {
            if (!preg_match(self::EMAIL_HASH_PATTERN, $m[0], $h)) return $m[0];
            if (!isset($isKept[$h[1]])) return '';
            $kept++;
            return $m[0];
        }, $html);
        $html = (string) preg_replace('/(<div class="ftitle"[^>]*>\s*<div[^>]*>)[^<]*(<\/div>)/',
            '${1}'.str_replace(array('\\', '$'), array('\\\\', '\\$'), $kept.' '.htmlspecialchars($resultsWord, ENT_QUOTES)).'${2}', $html, 1);
        if ($kept === 0 && strpos($html, '<div class="bDiv">') !== false) {
            $html = (string) preg_replace('/(<div class="bDiv">\s*<table\b[^>]*>)/',
                '${1}<tr><td></td><td><div style="margin:10px 0;color:#888;">'.str_replace(array('\\', '$'), array('\\\\', '\\$'), htmlspecialchars($emptyText, ENT_QUOTES)).'</div></td><td></td></tr>', $html, 1);
        }
        $html = str_replace(array('<b>', '</b>'), '', $html);
        return self::maskEmailView($html, $values, $keep, $mask);
    }

    /**
     * One email as Email Logging shows it (EmailLoggingController:view), or the search
     * results' preview text: the To/CC/BCC lists (including phone numbers for SMS), every
     * email address not in $keep, and the hidden values in the subject and body are masked.
     * Attachment download links are removed (their names stay): an attachment can be a PDF
     * of survey responses or an uploaded file, which the module can't look inside.
     */
    public static function maskEmailView(string $html, array $values, array $keep, string $mask): string {
        $m = htmlspecialchars($mask, ENT_QUOTES);
        // attachment links: <a target='_blank' href='...type=email_attachment...'>name (size)</a>
        $html = (string) preg_replace('/<a\b[^>]*type=email_attachment[^>]*>(.*?)<\/a>/is', '$1', $html);
        // recipient lists after the To:, CC: and BCC: labels, up to the next tag
        $html = (string) preg_replace_callback('/(\b(?:To|CC|BCC):(?:<\/span>)?\s*)([^<]+)/', function ($mm) use ($keep, $m) {
            return $mm[1].self::maskAddressList($mm[2], $keep, $m);
        }, $html);
        $html = self::maskEmailAddresses($html, $keep, $m);
        return self::maskKnownValues($html, $values, $mask);
    }

    /**
     * Addresses and phone numbers typed into alert settings (To, CC, BCC, phone number),
     * not the [field] references that pipe participants' addresses.
     */
    public static function typedAddresses(array $settings): array {
        $out = array();
        foreach ($settings as $s) {
            $s = (string) preg_replace('/\[[^\]]*\]/', ' ', (string) $s);
            foreach (preg_split('/[;,\r\n]+/', $s) as $item) {
                if (preg_match('/<([^>]+)>/', $item, $angle)) $item = $angle[1];   // Name <address>
                $item = trim($item, " \t\r\n'\"<>");
                if ($item === '') continue;
                if (strpos($item, '@') !== false || strlen(preg_replace('/\D/', '', $item)) >= 6) $out[] = $item;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Alerts: which masked users an alert goes to. $settings are its To, CC, BCC and phone
     * number settings (as saved, or as posted from the Edit alert dialog); $recipients is
     * username => that user's email addresses and phone numbers.
     * @return string[] usernames
     */
    public static function maskedAlertRecipients(array $settings, array $recipients): array {
        $typed = self::typedAddresses($settings);
        $out = array();
        foreach ($recipients as $user => $addresses) {
            foreach ($typed as $address) {
                if (self::isKeptAddress($address, (array) $addresses)) { $out[] = (string) $user; break; }
            }
        }
        return $out;
    }

    /**
     * Alerts with role-based recipients (REDCap 17.6+, seen on 17.6.10): the masked roles
     * among them. They're posted from the Edit alert dialog, and saved in redcap_alerts.roles,
     * as JSON: [{"role_id":"5073","dag_scope":"all_dags","same_dag":0}].
     * @return string[] role IDs
     */
    public static function maskedAlertRoles($rolesJson, array $maskedRoles): array {
        $list = is_string($rolesJson) && trim($rolesJson) !== '' ? json_decode($rolesJson, true) : null;
        if (!is_array($list)) return array();
        $maskedRoles = array_map('strval', $maskedRoles);
        $out = array();
        foreach ($list as $item) {
            $id = is_array($item) && is_scalar($item['role_id'] ?? null) ? trim((string) $item['role_id']) : '';
            if ($id !== '' && in_array($id, $maskedRoles, true)) $out[$id] = true;
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * A value as it may appear on a page: dates (Y-M-D, as stored) are also shown as
     * D-M-Y and M-D-Y, with any time after them.
     * @return string[]
     */
    public static function displayVariants(string $value): array {
        $out = array($value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(.*)$/s', $value, $m)) {
            $out[] = $m[3].'-'.$m[2].'-'.$m[1].$m[4];
            $out[] = $m[2].'-'.$m[3].'-'.$m[1].$m[4];
        }
        return $out;
    }

    /** Replace whole-word occurrences of $values (longest first), in batches to keep each pattern small. */
    protected static function replaceValues(string $text, array $values, string $replacement, bool $caseless = true): string {
        $rep = str_replace(array('\\', '$'), array('\\\\', '\\$'), $replacement);
        $flags = $caseless ? 'iu' : 'u';
        foreach (array_chunk($values, 200) as $chunk) {
            $alt = implode('|', array_map(function ($v) { return preg_quote($v, '/'); }, $chunk));
            $new = preg_replace('/(?<![\p{L}\p{N}_.@-])(?:'.$alt.')(?![\p{L}\p{N}_@-]|\.[\p{L}\p{N}])/'.$flags, $rep, $text);
            if ($new !== null) $text = $new;
        }
        return $text;
    }

    // =====================================================================
    // Surveys opened from a form
    // =====================================================================

    /**
     * Whether opening this instrument as a survey would show a masked value: a masked
     * field is on it, or its labels, notes, choices or action tags, or the survey's own
     * texts ($extraTexts: instructions, completion text), pipe one.
     */
    public static function formShowsMasked(array $metadata, string $form, array $masked, array $extraTexts = array()): bool {
        $isMasked = array_fill_keys($masked, true);
        $texts = $extraTexts;
        foreach ($metadata as $field => $attr) {
            if (($attr['form_name'] ?? '') !== $form) continue;
            if (isset($isMasked[$field])) return true;
            foreach (array('element_label', 'element_note', 'element_enum', 'misc', 'element_preceding_header') as $key) {
                if (!empty($attr[$key])) $texts[] = (string) $attr[$key];
            }
        }
        foreach ($texts as $text) {
            foreach (self::fieldReferences((string) $text) as $ref) {
                if (isset($isMasked[$ref])) return true;
            }
        }
        return false;
    }

    /** Ids of the To lists in the Compose survey invitation dialog (Surveys/invite_participant_popup.php). */
    const COMPOSE_SELECTS = array('followupSurvEmailToDD', 'followupSurvPhoneToDD');

    /**
     * Compose survey invitation dialog: each email address or phone number offered in the
     * To lists is swapped for a token, so the page never holds it, and its text shows the
     * mask with REDCap's note kept, e.g. "--- (from Email field)". $map receives
     * token => address, for resolveComposeTokens() when the invitation is sent.
     * Left alone: the blank first option and REDCap's own "[undisclosed ...]" options,
     * whose value is a participant ID (REDCap reads fewer than 10 digits as one).
     * If $newToken returns '', the option is removed instead.
     */
    public static function maskComposeRecipients(string $html, string $mask, callable $newToken, array &$map): string {
        $ids = implode('|', self::COMPOSE_SELECTS);
        $m = htmlspecialchars($mask, ENT_QUOTES);
        $out = preg_replace_callback('/(<select\b[^>]*\bid=(["\'])(?:'.$ids.')\2[^>]*>)(.*?)(<\/select>)/is',
            function ($s) use ($m, $newToken, &$map) {
                $options = preg_replace_callback('/<option\b([^>]*)>(.*?)<\/option>/is', function ($o) use ($m, $newToken, &$map) {
                    if (!preg_match('/\bvalue=(["\'])(.*?)\1/s', $o[1], $v)) return $o[0];
                    $value = html_entity_decode($v[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if (trim($value) === '' || preg_match('/^\d{1,9}$/', $value)) return $o[0];
                    $token = (string) $newToken($value);
                    if ($token === '') return '';   // no token: the option is left out
                    $map[$token] = $value;
                    // REDCap's note after the address, e.g. "(from Participant List)"
                    $note = preg_match('/\s(\([^()<>]*\))\s*$/', $o[2], $n) ? ' '.$n[1] : '';
                    $attrs = str_replace($v[0], 'value="'.htmlspecialchars($token, ENT_QUOTES).'"', $o[1]);
                    return '<option'.$attrs.'>'.$m.$note.'</option>';
                }, $s[3]);
                return $s[1].($options === null ? '' : $options).$s[4];
            }, $html);
        return $out === null ? $html : $out;
    }

    /**
     * The token for an address in maskComposeRecipients(): 18 digits, so REDCap's dialog
     * accepts it as an email (a number) or a phone (digits), and it can't be a participant
     * ID (under 10 digits). It's a keyed hash of the address with a secret kept in the
     * user's session, so the same address gives the same token when the invitation is sent
     * (composeTokenMap()), and the address can't be worked out from it without the secret.
     */
    public static function composeToken(string $value, string $secret): string {
        $h = hash_hmac('sha256', $value, $secret);
        $n = hexdec(substr($h, 0, 15)) % 100000000000000000;   // 60 bits, then 17 digits
        return '9'.str_pad((string) $n, 17, '0', STR_PAD_LEFT);
    }

    /** token => address for the addresses REDCap could have offered (see composeToken()). */
    public static function composeTokenMap(array $addresses, string $secret): array {
        $map = array();
        foreach ($addresses as $a) {
            $a = (string) $a;
            if (trim($a) !== '') $map[self::composeToken($a, $secret)] = $a;
        }
        return $map;
    }

    /**
     * Sending a composed invitation: put back the real address for a token in the POSTed
     * email and phone. Returns the addresses put back (to mask in the reply).
     */
    public static function resolveComposeTokens(array &$post, array $map): array {
        $used = array();
        foreach (array('email', 'phone') as $key) {
            $v = isset($post[$key]) ? trim((string) $post[$key]) : '';
            if ($v !== '' && isset($map[$v])) {
                $post[$key] = $map[$v];
                $used[] = $map[$v];
            }
        }
        return $used;
    }

    // =====================================================================
    // User Rights CSV files (Upload or download users, roles, and assignments)
    // =====================================================================

    /** The module's column in the users and roles CSV files. */
    const RIGHTS_CSV_COLUMN = 'hide_identifier_fields';

    /** Export right codes in a CSV's forms_export / data_export (as in redcap_user_rights). */
    const CSV_EXPORT_FULL = '1';
    const CSV_EXPORT_REMOVE_IDENTIFIERS = '3';

    /** A CSV as REDCap's csvToArray() reads it (fgetcsv, no escape character): list of rows, BOM removed. */
    protected static function readCsv(string $csv, string $delimiter): array {
        if (substr($csv, 0, 3) === "\xEF\xBB\xBF") $csv = substr($csv, 3);
        $h = fopen('php://memory', 'w+');
        fwrite($h, trim($csv));
        rewind($h);
        $rows = array();
        while (($row = fgetcsv($h, 0, $delimiter, '"', '')) !== false) {
            if ($row === array(null)) continue;   // blank line
            $rows[] = $row;
        }
        fclose($h);
        return $rows;
    }

    /** Rows as REDCap's arrayToCsv() writes them (fputcsv, no escape character), no final line break. */
    protected static function writeCsv(array $rows, string $delimiter): string {
        $h = fopen('php://memory', 'w+');
        foreach ($rows as $row) fputcsv($h, $row, $delimiter, '"', '');
        rewind($h);
        $out = (string) stream_get_contents($h);
        fclose($h);
        return rtrim($out, "\r\n");
    }

    /**
     * Downloads: add the hide_identifier_fields column (1 or 0) as the last column.
     * $keyColumn is username (users file) or unique_role_name (roles file); $masked holds the
     * keys whose box is ticked (usernames in lower case). A BOM at the start is kept.
     */
    public static function addRightsCsvColumn(string $csv, string $keyColumn, array $masked, string $delimiter): string {
        $bom = substr($csv, 0, 3) === "\xEF\xBB\xBF" ? "\xEF\xBB\xBF" : '';
        $rows = self::readCsv($csv, $delimiter);
        if (empty($rows) || in_array(self::RIGHTS_CSV_COLUMN, $rows[0], true)) return $csv;
        $keyIndex = array_search($keyColumn, $rows[0], true);
        if ($keyIndex === false) return $csv;
        $isMasked = array();
        foreach ($masked as $k) $isMasked[strtolower((string) $k)] = true;
        $rows[0][] = self::RIGHTS_CSV_COLUMN;
        for ($i = 1; $i < count($rows); $i++) {
            $key = strtolower(trim((string) ($rows[$i][$keyIndex] ?? '')));
            $rows[$i][] = isset($isMasked[$key]) ? '1' : '0';
        }
        return $bom.self::writeCsv($rows, $delimiter);
    }

    /**
     * Uploads: take the hide_identifier_fields column out (REDCap doesn't know it), and for
     * every row that will be masked (set to 1 here, or left blank and masked now, per
     * $current), lower Full Data Set export to "Remove all identifier fields" in its
     * forms_export and data_export cells, as ticking the box in the dialog does.
     * Values: 1/0, y/n, yes/no, true/false (any case); blank = leave as it is.
     * @param array $current keys masked now (usernames in lower case)
     * @return array ['csv' => the file for REDCap (unchanged if the column isn't there),
     *                'values' => key => bool for the non-blank cells, 'errors' => string[]]
     */
    public static function takeRightsCsvColumn(string $csv, string $keyColumn, array $current, string $delimiter): array {
        $rows = self::readCsv($csv, $delimiter);
        $col = empty($rows) ? false : array_search(self::RIGHTS_CSV_COLUMN, $rows[0], true);
        if ($col === false) return array('csv' => $csv, 'values' => array(), 'errors' => array());
        $keyIndex = array_search($keyColumn, $rows[0], true);
        if ($keyIndex === false) {
            return array('csv' => $csv, 'values' => array(), 'errors' => array('The file has a '.self::RIGHTS_CSV_COLUMN.' column but no '.$keyColumn.' column.'));
        }
        $isCurrent = array();
        foreach ($current as $k) $isCurrent[strtolower((string) $k)] = true;
        $exportCols = array();
        foreach (array('forms_export', 'data_export') as $name) {
            $i = array_search($name, $rows[0], true);
            if ($i !== false) $exportCols[$name] = $i;
        }
        $values = array();
        $errors = array();
        foreach ($rows as $r => $row) {
            $cell = $row[$col] ?? '';
            array_splice($row, $col, 1);
            if ($r > 0) {
                $key = trim((string) ($row[$keyIndex > $col ? $keyIndex - 1 : $keyIndex] ?? ''));
                $v = strtolower(trim((string) $cell));
                $masked = null;
                if (in_array($v, array('1', 'y', 'yes', 'true'), true)) $masked = true;
                elseif (in_array($v, array('0', 'n', 'no', 'false'), true)) $masked = false;
                elseif ($v !== '') $errors[] = self::RIGHTS_CSV_COLUMN.' for "'.$key.'" is "'.trim((string) $cell).'": use 1 (hide) or 0 (show), or leave it blank to keep the current setting.';
                $lookup = $keyColumn === 'username' ? strtolower($key) : $key;
                if ($masked !== null && $key !== '') $values[$lookup] = $masked;
                $willMask = $masked ?? isset($isCurrent[strtolower($key)]);
                if ($willMask) {
                    foreach ($exportCols as $name => $i) {
                        $j = $i > $col ? $i - 1 : $i;
                        if (!isset($row[$j])) continue;
                        $row[$j] = $name === 'forms_export'
                            ? preg_replace('/:'.self::CSV_EXPORT_FULL.'(?=\s*(,|$))/', ':'.self::CSV_EXPORT_REMOVE_IDENTIFIERS, (string) $row[$j])
                            : (trim((string) $row[$j]) === self::CSV_EXPORT_FULL ? self::CSV_EXPORT_REMOVE_IDENTIFIERS : $row[$j]);
                    }
                }
            }
            $rows[$r] = $row;
        }
        return array('csv' => self::writeCsv($rows, $delimiter), 'values' => $values, 'errors' => $errors);
    }

    // =====================================================================
    // Settings and checks
    // =====================================================================

    /** The mask text to use: the setting, or the default if blank or too long. */
    public static function maskText($setting): string {
        $s = is_string($setting) ? trim($setting) : '';
        if ($s === '' || mb_strlen($s, 'UTF-8') > self::MAX_MASK_LENGTH) return self::DEFAULT_MASK;
        return $s;
    }

    /** Error message for an invalid Mask text setting, or null. */
    public static function maskTextError($setting): ?string {
        if (is_string($setting) && mb_strlen(trim($setting), 'UTF-8') > self::MAX_MASK_LENGTH) {
            return 'Mask text: use '.self::MAX_MASK_LENGTH.' characters or fewer.';
        }
        return null;
    }

    /**
     * Setup problems that let identifiers show to masked users. Each is
     * array('level' => 'warning'|'info'|'ok', 'text' => plain text). Warnings are also shown
     * on the User Rights page; info and ok only in the Configure dialog.
     * @param array $labels other piped labels: description => label text
     *        (custom event labels, repeating instance labels)
     */
    public static function setupChecks(array $metadata, string $recordIdField, string $customRecordLabel,
                                       string $secondaryPk, bool $secondaryShown, array $labels = array()): array {
        $checks = array();
        $identifiers = self::identifierFields($metadata, $recordIdField);
        $isId = array_fill_keys($identifiers, true);

        if (($metadata[$recordIdField]['field_phi'] ?? '') === '1') {
            $checks[] = array('level' => 'warning', 'text' => 'The record ID field "'.$recordIdField.'" is marked as an Identifier. Record IDs are shown everywhere (record lists, URLs, Logging) and can\'t be hidden; use study numbers, not MRNs or names.');
        } else {
            $checks[] = array('level' => 'ok', 'text' => 'The record ID field "'.$recordIdField.'" isn\'t marked as an Identifier (its values aren\'t checked: use study numbers, not MRNs or names).');
        }

        $piped = array_values(array_filter(self::fieldReferences($customRecordLabel), function ($f) use ($isId) { return isset($isId[$f]); }));
        if (!empty($piped)) {
            $checks[] = array('level' => 'ok', 'text' => 'The Custom Record Label pipes Identifier fields ('.implode(', ', $piped).'). Users with "Hide identifier fields" ticked see the mask text in their place.');
        }
        if ($secondaryPk !== '' && $secondaryShown && isset($isId[$secondaryPk])) {
            $checks[] = array('level' => 'ok', 'text' => 'The Secondary Unique Field "'.$secondaryPk.'" is an Identifier and its value is shown next to the record ID. Users with "Hide identifier fields" ticked see the mask text instead.');
        }
        foreach ($labels as $where => $label) {
            $pipedHere = array_values(array_filter(self::fieldReferences((string) $label), function ($f) use ($isId) { return isset($isId[$f]); }));
            if (!empty($pipedHere)) {
                $checks[] = array('level' => 'ok', 'text' => $where.' pipes Identifier fields ('.implode(', ', $pipedHere).'). Users with "Hide identifier fields" ticked see the mask text in their place.');
            }
        }
        $derived = self::derivedFields($metadata, $identifiers);
        if (!empty($derived)) {
            $checks[] = array('level' => 'warning', 'text' => 'These fields copy Identifier fields but aren\'t marked as Identifiers: '.implode(', ', $derived).'. The module hides them too, but exports and the API don\'t: mark them as Identifiers.');
        }
        $transformed = self::transformedFields($metadata, array_merge($identifiers, $derived));
        if (!empty($transformed)) {
            $list = array();
            foreach ($transformed as $field => $info) $list[] = $field.' (from '.implode(', ', $info['from']).')';
            $checks[] = array('level' => 'info', 'text' => 'These fields are calculated from Identifier fields without copying them, so users with "Hide identifier fields" ticked see them: '.implode(', ', $list).'. Check none of them can be turned back into the identifier (e.g. an age in days, or in years with decimals, plus a visible visit date gives the date of birth).');
            $precise = array_keys(array_filter($transformed, function ($info) { return $info['precise']; }));
            if (!empty($precise)) {
                $checks[] = array('level' => 'warning', 'text' => 'These fields use an Identifier field in datediff() in days, hours, minutes or seconds, and are shown to users with "Hide identifier fields" ticked: '.implode(', ', $precise).'. With the other date visible, the result gives the identifier date back: use years or months and round the result, or mark the field as an Identifier.');
            }
        }
        return $checks;
    }
}
