<?php
/*
 * Production Rebels – Termine
 * ---------------------------
 * Holt termine.json aus dem GitHub-Repo, prüft sie und legt sie in ./data ab.
 * Der Abruf läuft von Server zu Server: Besucher verbinden sich nicht mit GitHub.
 * Klappt ein Abruf nicht, bleibt der letzte gültige Stand online.
 */

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-cache');

const QUELLE    = 'https://raw.githubusercontent.com/96249wyptw-ai/production-rebles-09-06-12/main/termine.json';
const DATA_DIR  = __DIR__ . '/data';
const CACHE     = DATA_DIR . '/termine.json';
const VERSUCH   = DATA_DIR . '/termine-versuch';
const FRISCH    = 6 * 3600;    // alle 6 Stunden neu nachsehen
const PAUSE     = 600;         // nach einem Fehlversuch 10 Minuten warten
const MAX_BYTES = 100000;

function ensure_data(): void {
    if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0750, true); }
    $ht = DATA_DIR . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht,
            "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n" .
            "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
}

function holen(string $url): ?string {
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
        $r = curl_exec($c);
        $ok = curl_getinfo($c, CURLINFO_HTTP_CODE) === 200;
        return $ok && is_string($r) ? $r : null;
    }
    $r = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 5]]));
    return is_string($r) ? $r : null;
}

/* Nur bekannte Felder in erwarteter Form durchlassen, sonst null */
function pruefen(?string $roh): ?string {
    if ($roh === null || strlen($roh) > MAX_BYTES) { return null; }
    $d = json_decode($roh, true);
    if (!is_array($d) || !isset($d['termine']) || !is_array($d['termine'])) { return null; }
    $zeit = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/';
    $liste = [];
    foreach ($d['termine'] as $t) {
        if (!is_array($t)) { return null; }
        foreach (['titel', 'start', 'ende', 'ort'] as $f) {
            if (!isset($t[$f]) || !is_string($t[$f]) || $t[$f] === '') { return null; }
        }
        if (!preg_match($zeit, $t['start']) || !preg_match($zeit, $t['ende'])) { return null; }
        $link = isset($t['link']) && is_string($t['link']) && strpos($t['link'], 'https://') === 0 ? $t['link'] : '';
        $liste[] = ['titel' => $t['titel'], 'start' => $t['start'], 'ende' => $t['ende'], 'ort' => $t['ort'], 'link' => $link];
    }
    $j = json_encode(['stand' => (string)($d['stand'] ?? ''), 'termine' => $liste], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $j === false ? null : $j;
}

ensure_data();
$alt = is_file(CACHE) ? (string)file_get_contents(CACHE) : null;
$veraltet = $alt === null || time() - (int)filemtime(CACHE) > FRISCH;
$pause = is_file(VERSUCH) && time() - (int)filemtime(VERSUCH) < PAUSE;

if ($veraltet && !$pause) {
    @touch(VERSUCH);
    $neu = pruefen(holen(QUELLE));
    if ($neu !== null) {
        @file_put_contents(CACHE, $neu, LOCK_EX);
        $alt = $neu;
    }
}
if ($alt === null) { http_response_code(503); $alt = '{"termine":[]}'; }
echo $alt;
