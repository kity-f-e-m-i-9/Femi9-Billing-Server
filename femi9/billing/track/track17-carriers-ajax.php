<?php
// select2 remote-search source for the "Update Tracking" modal's Carrier
// dropdown — searches the bundled 17Track carrier catalogue
// (shared/track17-carriers.json, 3,681 carriers, refreshed 2026-12-29 from
// res.17track.net/asset/carrier/info/carrier.all.json) so Track staff can
// pick the exact carrier 17Track itself would show, instead of us guessing
// one from freehand courier-name text. India-based carriers are ranked
// first since this business's couriers are almost always Indian.
include("checksession.php");
header('Content-Type: application/json');
error_reporting(0);

$q = trim($_GET['q'] ?? '');
$carriersFile = __DIR__ . '/../shared/track17-carriers.json';
$carriers = json_decode(file_get_contents($carriersFile), true) ?: [];

if ($q === '') {
    // No search yet — show India carriers first (most relevant default list).
    $results = array_values(array_filter($carriers, fn($c) => $c['country'] === 'IN'));
} else {
    $needle = strtolower($q);
    $results = array_values(array_filter($carriers, fn($c) => stripos($c['name'], $needle) !== false));
    usort($results, function ($a, $b) use ($needle) {
        $aIn = $a['country'] === 'IN' ? 0 : 1;
        $bIn = $b['country'] === 'IN' ? 0 : 1;
        if ($aIn !== $bIn) return $aIn <=> $bIn;
        $aStarts = stripos($a['name'], $needle) === 0 ? 0 : 1;
        $bStarts = stripos($b['name'], $needle) === 0 ? 0 : 1;
        if ($aStarts !== $bStarts) return $aStarts <=> $bStarts;
        return strlen($a['name']) <=> strlen($b['name']);
    });
}

$results = array_slice($results, 0, 50);
$out = array_map(fn($c) => ['id' => $c['id'], 'text' => $c['name'] . ($c['country'] ? ' (' . $c['country'] . ')' : '')], $results);

echo json_encode(['results' => $out]);
