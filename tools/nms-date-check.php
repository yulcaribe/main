<?php
// Read-only diagnostic for the saved production NMS initial-load checkpoint.
// Run with the same PHP CLI binary as the regular NMS cron. No API or DB calls.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
function report(array $data): void {
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), PHP_EOL;
}
function fullDate(?string $raw): ?string {
    $raw = trim((string)$raw);
    if ($raw === '' || strtoupper($raw) === 'PERM') return null;
    try {
        $utc = new DateTimeZone('UTC');
        if (preg_match('/^\d{12}$/D', $raw) || preg_match('/^\d{14}$/D', $raw)) {
            $date = DateTimeImmutable::createFromFormat(strlen($raw) === 12 ? '!YmdHi' : '!YmdHis', $raw, $utc);
            // Match the current production parser, including PHP-version behavior.
            return $date instanceof DateTimeImmutable && DateTimeImmutable::getLastErrors() === false ? $date->format('Y-m-d H:i:s') : null;
        }
        $date = new DateTimeImmutable($raw, $utc);
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) return null;
        return $date->setTimezone($utc)->format('Y-m-d H:i:s');
    } catch (Throwable $e) { return null; }
}
function childText(DOMNode $parent, string $name): ?string {
    foreach ($parent->childNodes as $child) {
        if ($child instanceof DOMElement && $child->localName === $name) {
            $v = trim($child->textContent); return $v === '' ? null : $v;
        }
    }
    return null;
}
$info = ['php_version' => PHP_VERSION, 'checked_at_utc' => gmdate('c')];
$fh = null;
try {
    $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'yulcaribe_nms';
    $progress = $dir . DIRECTORY_SEPARATOR . 'initial_progress_production.json';
    if (!is_file($progress)) throw new RuntimeException('Saved production checkpoint not found in CLI temp directory.');
    $state = json_decode(file_get_contents($progress), true, 512, JSON_THROW_ON_ERROR);
    $info['phase'] = $state['phase'] ?? null;
    $info['checkpoint_processed'] = (int)($state['processed'] ?? 0);
    $info['expected'] = $state['expected'] ?? null;
    if (($state['phase'] ?? '') !== 'import') throw new RuntimeException('Checkpoint is not in import phase.');
    $path = (string)($state['recordsPath'] ?? '');
    if (dirname($path) !== $dir || is_link($path) || !preg_match('/^initial_production_[0-9]+_[0-9]+\.bin\.xml\.records$/D', basename($path)) || !is_file($path)) throw new RuntimeException('Saved record spool not accessible.');
    if (filesize($path) !== (int)($state['recordsBytes'] ?? -1)) throw new RuntimeException('Saved record spool size differs from checkpoint.');
    $fh = fopen($path, 'rb');
    if (!$fh || fseek($fh, (int)$state['byteOffset']) !== 0) throw new RuntimeException('Could not read saved record offset.');
    $defaults = [
        'xmlns'=>'http://www.aixm.aero/schema/5.1/message', 'xmlns:aixm'=>'http://www.aixm.aero/schema/5.1',
        'xmlns:event'=>'http://www.aixm.aero/schema/5.1/event', 'xmlns:xlink'=>'http://www.w3.org/1999/xlink',
        'xmlns:xsi'=>'http://www.w3.org/2001/XMLSchema-instance', 'xmlns:gml'=>'http://www.opengis.net/gml/3.2',
        'xmlns:fnse'=>'http://www.aixm.aero/schema/5.1/extensions/FAA/FNSE', 'xmlns:fns'=>'urn:us.gov.dot.faa.aim.fns'
    ];
    libxml_use_internal_errors(true);
    $scanned = 0;
    for ($i = 1; $i <= 500; $i++) {
        $line = fgets($fh, 33554433);
        if ($line === false && feof($fh)) break;
        if ($line === false || !str_ends_with($line, "\n")) throw new RuntimeException('Incomplete record spool line.');
        $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $xml = $record['xml'];
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) throw new RuntimeException('Unexpected XML declaration.');
        $attrs = '';
        foreach (array_replace($defaults, $record['namespaces'] ?? []) as $key => $uri) {
            if ($key !== 'xmlns' && !preg_match('/^xmlns:[A-Za-z_][A-Za-z0-9_.-]*$/D', $key)) continue;
            $attrs .= ' ' . $key . '="' . htmlspecialchars((string)$uri, ENT_QUOTES | ENT_XML1, 'UTF-8') . '"';
        }
        $doc = new DOMDocument();
        $loaded = $doc->loadXML('<nmswrap' . $attrs . '>' . $xml . '</nmswrap>', LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        if (!$loaded) throw new RuntimeException('Could not parse snapshot record ' . ($info['checkpoint_processed'] + $i));
        $xp = new DOMXPath($doc);
        $root = $xp->query('//*[local-name()="AIXMBasicMessage"]')->item(0);
        if (!$root instanceof DOMElement) throw new RuntimeException('Missing AIXM message.');
        $notam = $xp->query('.//*[local-name()="NOTAM"]', $root)->item(0);
        if (!$notam instanceof DOMElement) throw new RuntimeException('Missing NOTAM element.');
        $start = childText($notam, 'effectiveStart');
        $end = childText($notam, 'effectiveEnd');
        $startParsed = fullDate($start); $endParsed = fullDate($end);
        $scanned++;
        if (($start !== null && $startParsed === null) || ($end !== null && strtoupper($end) !== 'PERM' && $endParsed === null)) {
            report($info + [
                'result' => 'invalid_effective_date_found', 'record_number' => $info['checkpoint_processed'] + $i,
                'nms_id' => $root->getAttributeNS('http://www.opengis.net/gml/3.2', 'id') ?: $root->getAttribute('gml:id'),
                'effectiveStart' => $start, 'effectiveEnd' => $end, 'estimated' => childText($notam, 'estimated'),
                'parsedStart' => $startParsed, 'parsedEnd' => $endParsed
            ]);
            exit;
        }
    }
    report($info + ['result' => 'no_invalid_date_found_in_next_slice', 'records_checked' => $scanned]);
} catch (Throwable $e) {
    report($info + ['result' => 'diagnostic_error', 'message' => $e->getMessage()]);
} finally { if (is_resource($fh)) fclose($fh); }
