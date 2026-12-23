<?php
/*
 * Copyright (C) 2026 Łukasz Kopiszka
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License Version 2
 * as published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 */

require_once PLUGINS_DIR . '/LMSIptvErrorsPlugin/src/IptvMetrics.php';
require_once PLUGINS_DIR . '/LMSIptvErrorsPlugin/src/IptvAlerts.php';
require_once PLUGINS_DIR . '/LMSIptvErrorsPlugin/src/IptvLibrenms.php';
require_once PLUGINS_DIR . '/LMSIptvErrorsPlugin/src/IptvTimeline.php';
require_once PLUGINS_DIR . '/LMSIptvErrorsPlugin/src/IptvCustomers.php';
require_once PLUGINS_DIR . '/LMSIptvErrorsPlugin/src/IptvDod.php';

const IPTV_BASELINE_MIN_AGE = 1800; // porównanie z migawką starszą niż 30 min, najbliższą 1 h
const IPTV_BASELINE_TARGET = 3600;
const IPTV_HEAVY_MAX_AGE = 3600; // starszych danych szczegółowych podsumowanie nie pokazuje

// SEC: akcje ze skutkiem ubocznym (refresh=1, action=csv) tylko na POST z tokenem CSRF.
// Token = hash_hmac('sha256', session_id() . nazwa_akcji, klucz trzymany w sesji).
// GET na te akcje nie wykonuje nic — dostaje 303 do czystego URL (stare linki/zakładki nie wybuchają 405).
$iptv_method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$iptv_action = isset($_POST['action']) ? (string) $_POST['action'] : (isset($_GET['action']) ? (string) $_GET['action'] : '');
$iptv_table = isset($_POST['t']) ? (string) $_POST['t'] : (isset($_GET['t']) ? (string) $_GET['t'] : '');
$iptv_refresh = isset($_POST['refresh']) || isset($_GET['refresh']);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
if (empty($_SESSION['iptverrors_csrf_key'])) {
    $_SESSION['iptverrors_csrf_key'] = bin2hex(random_bytes(32));
}
$iptv_csrf_token = function ($action) {
    return hash_hmac('sha256', session_id() . $action, $_SESSION['iptverrors_csrf_key']);
};
$iptv_side_actions = array();
if ($iptv_refresh) {
    $iptv_side_actions[] = 'refresh';
}
if ($iptv_action === 'csv') {
    $iptv_side_actions[] = 'csv';
}
foreach ($iptv_side_actions as $iptv_side) {
    if ($iptv_method !== 'POST') {
        // GET (stary link/zakładka/refresh w URL): bezpieczne przekierowanie bez efektu ubocznego.
        $iptv_clean = '?m=iptverrors';
        if (!empty($_GET['view'])) {
            $iptv_clean .= '&view=' . urlencode((string) $_GET['view']);
        }
        header('HTTP/1.1 303 See Other');
        header('Location: ' . $iptv_clean);
        exit;
    }
    if (!hash_equals($iptv_csrf_token($iptv_side), (string) ($_POST['iptv_csrf'] ?? ''))) {
        header('HTTP/1.1 403 Forbidden');
        exit('Forbidden');
    }
}
// Od tego miejsca refresh=1 i action=csv są zweryfikowane (POST + token).
$iptv_force = $iptv_refresh;

// Widok: pusty = podsumowanie dla NOC (jeden ekran), reszta to szczegóły.
$mode = in_array($_GET['view'] ?? '', array('subnets', 'devices', 'streams', 'models', 'emg', 'loc_lms', 'loc_lnms', 'customers', 'flaps', 'ports'), true) ? $_GET['view'] : '';
// Ciężkie bloki (dekodery, kandydaci awarii, mapy korelacji, klienci, flapy, porty) tylko tam, gdzie są pokazywane lub eksportowane do CSV.
$heavy = in_array($mode, array('devices', 'emg', 'loc_lms', 'loc_lnms', 'customers', 'flaps', 'ports'), true)
    || ($iptv_action === 'csv' && in_array($iptv_table, array('devices', 'emg'), true));

// UX: filtr q (MAC / nazwa / IP / klient) — szablon używa {$iptv.q}, wiersze mają pole search.
$q = trim((string) ($_GET['q'] ?? $_POST['q'] ?? ''));
if (mb_strlen($q, 'UTF-8') > 64) {
    $q = mb_substr($q, 0, 64, 'UTF-8');
}

// PERF: TTL cache'u ciężkiego bloku = iptv-errors.cache_ttl (ten sam co cache metryk).
$cache_ttl = (int) ConfigHelper::getConfig('iptv-errors.cache_ttl', 30);

$client = new IptvMetrics();
$result = $client->hasKey() ? $client->get($iptv_force) : null;
$data = $result['data'] ?? null;

$now = time();
$history = $client->hasKey() ? $client->history() : array();

// Migawka odniesienia (ok. 1 h temu) do kolumny zmian.
$baseline = null;
foreach ($history as $snap) {
    $age = $now - (int) $snap['t'];
    if ($age >= IPTV_BASELINE_MIN_AGE
        && ($baseline === null || abs($age - IPTV_BASELINE_TARGET) < abs(($now - (int) $baseline['t']) - IPTV_BASELINE_TARGET))) {
        $baseline = $snap;
    }
}
$baseline_min = $baseline ? (int) round(($now - (int) $baseline['t']) / 60) : null;

$delta = function ($key, $value) use ($baseline) {
    if ($baseline === null) {
        return null;
    }
    return (int) $value - (int) ($baseline['v'][$key] ?? 0);
};

// Mini wykres z historii 24 h + bieżąca wartość.
$spark = function ($key, $value) use ($history) {
    if (count($history) < 2) {
        return '';
    }
    $vals = array();
    foreach ($history as $snap) {
        $vals[] = (int) ($snap['v'][$key] ?? 0);
    }
    $vals[] = (int) $value;
    $max = max($vals);
    if ($max <= 0) {
        return '';
    }
    $w = 96;
    $h = 22;
    $n = count($vals);
    $pts = array();
    foreach ($vals as $i => $v) {
        $pts[] = round($i * $w / max(1, $n - 1), 1) . ',' . round($h - 1 - ($v / $max) * ($h - 3), 1);
    }
    return implode(' ', $pts);
};

$view = array(
    'mode' => $mode,
    'q' => $q,
    // Tokeny CSRF do formularzy POST (refresh / csv) — szablon dokłada hidden input iptv_csrf.
    'csrf' => array('refresh' => $iptv_csrf_token('refresh'), 'csv' => $iptv_csrf_token('csv')),
    'has_key' => $client->hasKey(),
    'error' => $result['error'] ?? null,
    'stale' => $result['stale'] ?? false,
    'fetched' => $result['fetched'] ?? null,
    'age' => isset($result['fetched']) ? $now - (int) $result['fetched'] : null,
    'has_data' => $data !== null,
    'baseline_min' => $baseline_min,
    'history_count' => count($history),
    'snapshot_age' => $history ? $now - (int) end($history)['t'] : null,
    'history_hours' => count($history) > 1 ? round(($now - (int) $history[0]['t']) / 3600, 1) : 0,
    // Wersja assetów (cache-busting CSS/JS przy zmianie plików w repo).
    'asset_ver' => max(
        (int) @filemtime(__DIR__ . '/../templates/iptverrors.css'),
        (int) @filemtime(__DIR__ . '/../templates/iptverrors.js')
    ),
);

if ($data !== null) {
    // Wartość błędów dekodera powyżej progu to odstająca (np. 1919252014 w zdarzeniu SGT). Nie liczymy jej jako błędów.
    $anomaly_min = 1000;

    $stb = $client->getStbRegistry($iptv_force);
    $registered = array();
    foreach ($stb['map'] as $r) {
        $registered[$r['model']] = ($registered[$r['model']] ?? 0) + 1;
    }
    $registered_total = array_sum($registered);
    $overall_rate = $registered_total > 0 ? $data['total_errors'] * 100 / $registered_total : null;

    $models = array();
    foreach ($data['models'] as $name => $m) {
        $reg = $registered[$name] ?? 0;
        $models[] = array(
            'name' => $name, 'errors' => $m['errors'], 'emergency' => $m['emergency'],
            'registered' => $reg,
            'rate' => $reg > 0 ? round($m['errors'] * 100 / $reg, 1) : null,
            'delta' => $delta('model:' . $name, $m['errors']),
            // FEAT(diag): porównanie dzień-do-dnia (vs ~24 h temu); null gdy brak migawki sprzed 24 h.
            'dod' => IptvDod::compare($history, 'model:' . $name, $now),
            'spark' => $spark('model:' . $name, $m['errors']),
            'share' => $data['total_errors'] > 0 ? round($m['errors'] * 100 / $data['total_errors']) : 0,
        );
    }
    usort($models, function ($a, $b) {
        return [$b['errors'], $b['emergency']] <=> [$a['errors'], $a['emergency']];
    });

    $subnets = array();
    foreach ($data['subnets'] as $cidr => $n) {
        $num = '';
        $label = $n['name'];
        if (preg_match('/^\s*(\d+)\s*-\s*(.*)$/u', $n['name'], $mm)) {
            $num = $mm[1];
            $label = $mm[2];
        }
        $subnets[] = array(
            'cidr' => $cidr, 'num' => $num, 'label' => $label,
            'errors' => $n['errors'], 'emergency' => $n['emergency'],
            'delta' => $delta('subnet:' . $cidr, $n['errors']),
            // FEAT(diag): DoD per podsieć (klucz subnet:CIDR); null = brak danych sprzed 24 h.
            'dod' => IptvDod::compare($history, 'subnet:' . $cidr, $now),
            'spark' => $spark('subnet:' . $cidr, $n['errors']),
        );
    }
    usort($subnets, function ($a, $b) {
        return [$b['emergency'], $b['errors']] <=> [$a['emergency'], $a['errors']];
    });

    // FEAT(diag): udział podsieci w sumie błędów (TOP PODSIECI) + health score 0-100 (100 = najgorzej).
    // Wagi: błędy vs max_subnet 50%, awaria 30%, trend Δ z historii 20%.
    $subnet_sum = array_sum(array_column($subnets, 'errors'));
    $max_subnet = max(1, max(array_column($subnets, 'errors') ?: array(1)));
    foreach ($subnets as &$sn) {
        $sn['share'] = $subnet_sum > 0 ? round($sn['errors'] * 100 / $subnet_sum, 1) : 0;
        $err_part = $sn['errors'] / $max_subnet;
        $emg_part = $sn['emergency'] > 0 ? 1 : 0;
        $base = max(1, $sn['errors'] - (int) ($sn['delta'] ?? 0));
        $trend_part = ($sn['delta'] !== null && $sn['delta'] > 0) ? min(1, $sn['delta'] / $base) : 0;
        $sn['health'] = max(0, min(100, (int) round(100 * (0.5 * $err_part + 0.3 * $emg_part + 0.2 * $trend_part))));
    }
    unset($sn);
    // Top-3 najgorsze podsieci wg health — alerty na podsumowaniu (view='').
    $worst_subnets = $subnets;
    usort($worst_subnets, function ($a, $b) {
        return [$b['health'], $b['errors']] <=> [$a['health'], $a['errors']];
    });
    $worst_subnets = array_values(array_filter(array_slice($worst_subnets, 0, 3), function ($s) {
        return $s['health'] > 0;
    }));

    // API zwraca czasem total=0 przy awarii w modelu/podsieci, więc bierzemy największą z trzech wartości.
    $emergency_total = max(
        $data['total_emergency'],
        array_sum(array_column($models, 'emergency')),
        array_sum(array_column($subnets, 'emergency'))
    );

    // Modele i podsieci w stanie awaryjnym (kandydaci awarii + alerty).
    $emg_models = array();
    foreach ($models as $mo) {
        if ($mo['emergency'] > 0) {
            $emg_models[$mo['name']] = true;
        }
    }
    $emg_subnets = array_values(array_filter($subnets, function ($sn) {
        return $sn['emergency'] > 0;
    }));

    $streams = array();
    foreach ($data['streams'] as $group => $errors) {
        $streams[] = array(
            'group' => $group, 'errors' => $errors,
            'delta' => $delta('stream:' . $group, $errors),
            // FEAT(diag): DoD per grupa multicast (klucz stream:grupa).
            'dod' => IptvDod::compare($history, 'stream:' . $group, $now),
            'spark' => $spark('stream:' . $group, $errors),
        );
    }
    usort($streams, function ($a, $b) {
        return $b['errors'] <=> $a['errors'] ?: strnatcmp($a['group'], $b['group']);
    });

    // Wnioski: tylko fakty wynikające z danych. ($subnet_sum policzone wyżej, przy health score.)
    $insights = array();
    $with_err = count(array_filter($subnets, function ($s) {
        return $s['errors'] > 0;
    }));
    if ($data['total_errors'] === 0 && $subnet_sum === 0) {
        $insights[] = array('ok', trans('Brak dekoderów z błędami.'));
    }
    if ($emergency_total > 0) {
        $emg_models_txt = array();
        foreach ($models as $m) {
            if ($m['emergency'] > 0) {
                $emg_models_txt[] = $m['name'] . ' (' . $m['emergency'] . ')';
            }
        }
        $emg_subnets_txt = array();
        foreach ($subnets as $s) {
            if ($s['emergency'] > 0) {
                $emg_subnets_txt[] = ($s['num'] !== '' ? $s['num'] . ' ' : '') . $s['label'] . ' (' . $s['emergency'] . ')';
            }
        }
        $insights[] = array('bad', sprintf(
            trans('Dekodery w stanie awaryjnym: %d. Modele: %s.'),
            $emergency_total,
            implode(', ', $emg_models_txt)
        ) . ($emg_subnets_txt ? ' ' . trans('Podsieci') . ': ' . implode(', ', $emg_subnets_txt) . '.' : ''));
    }
    // Model może dominować tylko dlatego, że jest liczny. Porównujemy stawkę błędów (błędy / zarejestrowane dekodery) ze średnią.
    $dominant_by_size = $models && $data['total_errors'] > 0 && $models[0]['share'] >= 50
        && $models[0]['rate'] !== null && $overall_rate > 0 && $models[0]['rate'] <= $overall_rate * 1.2;
    if ($dominant_by_size) {
        $insights[] = array('info', sprintf(
            trans('Model %s ma %d%% błędów, ale to %d%% zarejestrowanych dekoderów. Stawka błędów (%s%%) jest zbliżona do średniej (%s%%). To nie wskazuje na wadę modelu.'),
            $models[0]['name'], $models[0]['share'], round($models[0]['registered'] * 100 / $registered_total),
            $models[0]['rate'], round($overall_rate, 1)
        ));
    } elseif ($models && $data['total_errors'] > 0 && $models[0]['share'] >= 50) {
        $insights[] = array('warn', sprintf(
            trans('Model %s ma %d%% wszystkich błędów dekoderów (%d z %d).'),
            $models[0]['name'], $models[0]['share'], $models[0]['errors'], $data['total_errors']
        ));
    }
    if ($subnet_sum > 0) {
        $top = $subnets;
        usort($top, function ($a, $b) {
            return $b['errors'] <=> $a['errors'];
        });
        $top3 = array_slice($top, 0, 3);
        $names = array_map(function ($s) {
            return ($s['num'] !== '' ? $s['num'] . ' ' : '') . $s['label'] . ' (' . $s['errors'] . ')';
        }, $top3);
        $insights[] = array('info', sprintf(
            trans('Błędy w %d z %d podsieci. Trzy największe to %d%% błędów podsieci: %s.'),
            $with_err, count($subnets), round(array_sum(array_column($top3, 'errors')) * 100 / $subnet_sum), implode('; ', $names)
        ));
    }
    $stream_sum = array_sum(array_column($streams, 'errors'));
    if ($stream_sum > 0) {
        $with_stream = count(array_filter($streams, function ($s) {
            return $s['errors'] > 0;
        }));
        $insights[] = array('info', sprintf(
            trans('Błędy w %d z %d grup multicast. Najwięcej: %s (%d błędów, %d%%).'),
            $with_stream, count($streams), $streams[0]['group'], $streams[0]['errors'], round($streams[0]['errors'] * 100 / $stream_sum)
        ));
    }
    if ($baseline !== null) {
        $rising = array();
        foreach ($subnets as $s) {
            if ($s['delta'] !== null && $s['delta'] >= 5 && $s['delta'] * 100 >= 20 * max(1, $s['errors'] - $s['delta'])) {
                $rising[] = ($s['num'] !== '' ? $s['num'] . ' ' : '') . $s['label'] . ' (+' . $s['delta'] . ')';
            }
        }
        if ($rising) {
            $insights[] = array('warn', sprintf(trans('Wzrost błędów w podsieciach od ok. %d min: %s.'), $baseline_min, implode('; ', $rising)));
        }
    }

    // Co sprawdzić: podpowiedzi z progami, wyłącznie na podstawie rozkładu danych.
    $hints = array();
    $share_subnets = count($subnets) ? round($with_err * 100 / count($subnets)) : 0;
    $with_stream_n = count(array_filter($streams, function ($x) {
        return $x['errors'] > 0;
    }));
    $share_streams = count($streams) ? round($with_stream_n * 100 / count($streams)) : 0;
    if ($subnet_sum > 0 && $share_subnets >= 75 && $share_streams >= 75) {
        $hints[] = sprintf(
            trans('Błędy są w %d%% podsieci i %d%% grup multicast. Taki rozkład sugeruje przyczynę wspólną. Sprawdź źródło sygnału, rdzeń sieci multicast i dekodery, zanim zaczniesz od pojedynczej podsieci.'),
            $share_subnets, $share_streams
        );
    }
    if ($subnet_sum > 0) {
        $top_sub = $subnets;
        usort($top_sub, function ($a, $b) {
            return $b['errors'] <=> $a['errors'];
        });
        $sh = round($top_sub[0]['errors'] * 100 / $subnet_sum);
        if ($sh >= 20) {
            $hints[] = sprintf(
                trans('Podsieć %s (%s) ma %d%% błędów podsieci. Sprawdź OLT lub przełącznik tej podsieci i jego uplink.'),
                $top_sub[0]['label'], $top_sub[0]['cidr'], $sh
            );
        }
    }
    if ($stream_sum > 0 && round($streams[0]['errors'] * 100 / $stream_sum) >= 15) {
        $hints[] = sprintf(
            trans('Grupa %s ma %d%% błędów strumieni. Sprawdź źródło i enkoder tego kanału.'),
            $streams[0]['group'], round($streams[0]['errors'] * 100 / $stream_sum)
        );
    }
    if (!$dominant_by_size && $models && $data['total_errors'] > 0 && $models[0]['share'] >= 50) {
        $hints[] = sprintf(
            trans('Model %s dominuje (%d%%). Porównaj wersję firmware i ustawienia tych dekoderów z pozostałymi modelami.'),
            $models[0]['name'], $models[0]['share']
        );
    }
    if ($registered_total > 0 && $data['total_errors'] > $registered_total) {
        $hints[] = sprintf(
            trans('Suma błędów (%d) jest większa niż liczba zarejestrowanych dekoderów (%d). To prawdopodobnie błąd licznika SGT, nie prawdziwa awaria. Nie traktuj tej sumy jako liczby dekoderów.'),
            $data['total_errors'], $registered_total
        );
    }
    if ($emergency_total > 0) {
        $hints[] = trans('Dekoder w stanie awaryjnym: sprawdź go osobno w portalu SGT. Stan awaryjny to cięższy problem niż błędy.');
    }
    if (!$hints && $data['total_errors'] > 0) {
        $hints[] = trans('Brak wyraźnego wzorca w rozkładzie błędów. Obserwuj kolumnę Δ i wykresy 24 h.');
    }

    // PERF: maski CIDR precomputowane raz na render; in_cidr tylko porównuje gotowe wartości.
    $cidr_masks = array();
    foreach ($subnets as $sn) {
        $parts = explode('/', $sn['cidr']) + array('', '32');
        $netl = ip2long(trim((string) $parts[0]));
        $bits = $parts[1] ?? '32';
        if ($netl === false || !ctype_digit((string) $bits) || (int) $bits > 32) {
            continue;
        }
        $bits = (int) $bits;
        $cidr_masks[$sn['cidr']] = array(
            'net' => $netl,
            'mask' => $bits == 0 ? 0 : (~((1 << (32 - $bits)) - 1) & 0xFFFFFFFF),
        );
    }
    $in_cidr = function ($ip, $cidr) use ($cidr_masks) {
        if (!isset($cidr_masks[$cidr])) {
            return false;
        }
        $ipl = ip2long($ip);
        if ($ipl === false) {
            return false;
        }
        return ($ipl & $cidr_masks[$cidr]['mask']) === ($cidr_masks[$cidr]['net'] & $cidr_masks[$cidr]['mask']);
    };
    // Podsieci posortowane od najdłuższego prefiksu — pierwszy traf w pętli po podsieciach wygrywa.
    $subnets_by_bits = $subnets;
    usort($subnets_by_bits, function ($a, $b) {
        $ba = (int) (explode('/', $a['cidr'])[1] ?? 32);
        $bb = (int) (explode('/', $b['cidr'])[1] ?? 32);
        return $bb <=> $ba;
    });

    // Helper: klienci LMS po numerach klienta z SMS (customers.tv_cust_number).
    // SEC: bind IN ? zamiast konkatenacji. PERF: wyniki cache'owane w obrębie requestu —
    // ten sam numer nie jest pytany drugi raz (dekodery + kandydaci awarii).
    $cust_by_number_cache = array();
    $customers_by_numbers = function (array $numbers) use ($DB, &$cust_by_number_cache) {
        $numbers = array_values(array_unique(array_filter($numbers, function ($n) {
            return $n !== '' && ctype_digit((string) $n);
        })));
        $missing = array();
        foreach ($numbers as $n) {
            if (!array_key_exists($n, $cust_by_number_cache)) {
                $missing[] = $n;
            }
        }
        if ($missing) {
            foreach ($DB->GetAll("SELECT id, tv_cust_number, lastname, name FROM customers WHERE deleted = 0 AND tv_cust_number IN ?", array($missing)) ?: array() as $r) {
                $cust_by_number_cache[$r['tv_cust_number']] = array('id' => $r['id'], 'name' => trim($r['lastname'] . ' ' . $r['name']));
            }
            foreach ($missing as $n) {
                if (!array_key_exists($n, $cust_by_number_cache)) {
                    $cust_by_number_cache[$n] = null; // pamiętamy też „brak”, żeby nie pytać ponownie w tym requeście
                }
            }
        }
        $out = array();
        foreach ($numbers as $n) {
            $out[$n] = $cust_by_number_cache[$n];
        }
        return $out;
    };

    // Klient LibreNMS współdzielony przez heavy block i $view (librenms_on) — konstruktor tylko czyta config, bez zapytań sieciowych.
    $lnms = new IptvLibrenms();

    // PERF: ciężki blok (zdarzenia → dekodery → kandydaci awarii → mapy korelacji) wykonujemy tylko dla view=devices/emg/loc_*
    // (i CSV t=devices/emg), a wynik cache'ujemy w pliku z TTL = iptv-errors.cache_ttl — nie przy każdym renderze.
    $iptv_heavy_file = STORAGE_DIR . DIRECTORY_SEPARATOR . 'iptv-errors' . DIRECTORY_SEPARATOR . 'heavy-cache.json';
    $heavy_cache = null;
    if (is_readable($iptv_heavy_file)) {
        $hc = json_decode((string) file_get_contents($iptv_heavy_file), true);
        if (is_array($hc) && isset($hc['fetched'], $hc['data']) && is_array($hc['data'])) {
            $heavy_cache = $hc;
        }
    }
    $heavy_fresh = $heavy_cache !== null && ($now - (int) $heavy_cache['fetched']) < $cache_ttl;
    $H = null;
    if ($heavy) {
        if ($heavy_cache !== null && $heavy_fresh && !$iptv_force) {
            $H = $heavy_cache['data'];
        }
    } elseif ($heavy_cache !== null && ($now - (int) $heavy_cache['fetched']) < IPTV_HEAVY_MAX_AGE) {
        // Poza ciężkimi widokami bierzemy ostatni zachowany wynik (bez przeliczania); szablon podaje jego wiek.
        $H = $heavy_cache['data'];
    }
    if ($heavy && $H === null) {
        // flock na pliku lock (jak historia w IptvMetrics::recordHistory): dwa równoczesne
        // requesty nie mają liczyć tego samego ciężkiego bloku dwa razy.
        $heavy_lock_file = $iptv_heavy_file . '.lock';
        $heavy_lock = is_dir(dirname($iptv_heavy_file)) ? fopen($heavy_lock_file, 'c') : false;
        if ($heavy_lock !== false && flock($heavy_lock, LOCK_EX)) {
            @chmod($heavy_lock_file, 0600);
            // Double-check po locku: gdy czekaliśmy, inny request mógł już przebudować cache.
            $hc2 = is_readable($iptv_heavy_file) ? json_decode((string) file_get_contents($iptv_heavy_file), true) : null;
            if (!$iptv_force && is_array($hc2) && isset($hc2['fetched'], $hc2['data']) && is_array($hc2['data'])
                && ($now - (int) $hc2['fetched']) < $cache_ttl) {
                $H = $hc2['data'];
            }
        }
        if ($H === null) {
        // Dekodery z /api/errors (ostatnie ~200 zdarzeń), pogrupowane po MAC.
        $ev = $client->getEvents($iptv_force);
        $by_mac = array();
        foreach ($ev['events'] as $e) {
            $m = &$by_mac[$e['mac']];
            if (!isset($m)) {
                $m = array('mac' => $e['mac'], 'ip' => $e['ip'], 'model' => $e['model'], 'errors' => 0, 'anomaly' => 0, 'events' => 0, 'groups' => array(), 'ts' => 0);
            }
            $m['events']++;
            if ($e['errors'] > $anomaly_min) {
                $m['anomaly'] = max($m['anomaly'], $e['errors']);
            } else {
                $m['errors'] = max($m['errors'], $e['errors']);
            }
            $m['groups'][$e['group']] = true;
            if ($e['ts'] >= $m['ts']) {
                $m['ts'] = $e['ts'];
                $m['ip'] = $e['ip'] ?: $m['ip'];
            }
            unset($m);
        }

        // Klient w LMS: najpierw po MAC, potem po IP (dekodery IPTV zwykle nie są w LMS, więc to dopasowanie bywa puste).
        // SEC: zero konkatenacji danych z zewnątrz — bindy IN ?.
        $owner_by_mac = array();
        $owner_by_ip = array();
        $macs_ok = array_values(array_filter(array_keys($by_mac), function ($x) {
            return preg_match('/^[0-9a-f]{2}(:[0-9a-f]{2}){5}$/', $x);
        }));
        if ($macs_ok) {
            foreach ($DB->GetAll("SELECT lower(x.mac) AS mac, n.ownerid, c.lastname, c.name
                FROM macs x JOIN nodes n ON n.id = x.nodeid JOIN customers c ON c.id = n.ownerid
                WHERE n.ownerid IS NOT NULL AND lower(x.mac) IN ?", array($macs_ok)) ?: array() as $r) {
                $owner_by_mac[$r['mac']] = array('id' => $r['ownerid'], 'name' => trim($r['lastname'] . ' ' . $r['name']));
            }
        }
        $ips_long = array();
        foreach ($by_mac as $m) {
            $l = ip2long($m['ip']);
            if ($l !== false) {
                $ips_long[$l] = $m['ip'];
            }
        }
        if ($ips_long) {
            foreach ($DB->GetAll("SELECT n.ipaddr, n.ownerid, c.lastname, c.name
                FROM nodes n JOIN customers c ON c.id = n.ownerid
                WHERE n.ownerid IS NOT NULL AND n.ipaddr IN ?", array(array_map('intval', array_keys($ips_long)))) ?: array() as $r) {
                $owner_by_ip[(int) $r['ipaddr']] = array('id' => $r['ownerid'], 'name' => trim($r['lastname'] . ' ' . $r['name']));
            }
        }

        // Dekodery klientów z SMS SGT (przez LMSJamboxPlugin): MAC => numer klienta w SMS => klient LMS.
        $numbers = array();
        foreach ($by_mac as $mac => $m) {
            $n = $stb['map'][$mac]['cust_number'] ?? '';
            if ($n !== '' && ctype_digit($n)) {
                $numbers[] = $n;
            }
        }
        $cust_by_number = $customers_by_numbers($numbers);

        $devices = array();
        foreach ($by_mac as $m) {
            $label = '';
            $cidr = '';
            // Przy nakładających się podsieciach wygrywa najdłuższy prefiks (sortowanie + pierwszy traf).
            if ($m['ip'] !== '') {
                foreach ($subnets_by_bits as $sn) {
                    if ($in_cidr($m['ip'], $sn['cidr'])) {
                        $label = ($sn['num'] !== '' ? $sn['num'] . ' ' : '') . $sn['label'];
                        $cidr = $sn['cidr'];
                        break;
                    }
                }
            }
            $ipl = ip2long($m['ip']);
            $sms = $stb['map'][$m['mac']] ?? null;
            $owner = ($sms && isset($cust_by_number[$sms['cust_number']])) ? $cust_by_number[$sms['cust_number']]
                : ($owner_by_mac[$m['mac']] ?? ($ipl !== false ? ($owner_by_ip[$ipl] ?? null) : null));
            $groups = array_keys($m['groups']);
            usort($groups, 'strnatcmp');
            $devices[] = array(
                'mac' => strtoupper($m['mac']), 'ip' => $m['ip'], 'model' => $m['model'], 'subnet' => $label,
                'errors' => $m['errors'], 'anomaly' => $m['anomaly'], 'events' => $m['events'], 'groups' => $groups, 'ts' => $m['ts'],
                'customer_id' => $owner['id'] ?? null, 'customer_name' => $owner['name'] ?? null,
                'groups_n' => count($groups),
                'sms_number' => $sms['cust_number'] ?? '',
                'serial' => $sms['serial'] ?? '',
                'broken' => $sms['broken'] ?? false,
                'in_sms' => $sms !== null,
                'search' => mb_strtolower($m['mac'] . ' ' . $m['ip'] . ' ' . $m['model'] . ' ' . $label . ' ' . $cidr . ' ' . implode(' ', $groups) . ' ' . ($owner['name'] ?? '') . ' ' . ($sms['cust_number'] ?? '') . ' ' . ($sms['serial'] ?? ''), 'UTF-8'),
            );
        }
        usort($devices, function ($a, $b) {
            return [$b['errors'], $b['events']] <=> [$a['errors'], $a['events']] ?: strcmp($a['mac'], $b['mac']);
        });

        // Korelacja per klient: ilu jego dekoderów ma błędy (klient z >1 STB w błędach = zwykle problem po stronie klienta).
        $stb_err_by_cust = array();
        foreach ($devices as $d) {
            if ($d['errors'] > 0 && $d['customer_id']) {
                $stb_err_by_cust[$d['customer_id']] = ($stb_err_by_cust[$d['customer_id']] ?? 0) + 1;
            }
        }
        foreach ($devices as $i => $d) {
            $devices[$i]['customer_stb_n'] = $d['customer_id'] ? ($stb_err_by_cust[$d['customer_id']] ?? 0) : 0;
        }

        // Dekodery w stanie awaryjnym: API podaje tylko liczby (model, podsieć), nie MAC. Kandydaci to dekodery z SMS SGT
        // o modelu i adresie IP pasującym do modelu i podsieci z awarią. To założenie, nie dane z API.
        // FEAT: budujemy też przy samej podsieci awaryjnej (bez modeli z API) + komunikat przyczyny.
        $candidates = array();
        $emg_reason = '';
        if ($emg_subnets) {
            $with_models = (bool) $emg_models;
            $with_errors_mac = array();
            foreach ($devices as $d) {
                $with_errors_mac[strtolower($d['mac'])] = $d['errors'];
            }
            foreach ($stb['map'] as $mac => $r) {
                $ip = (string) ($r['stb_ip'] ?? '');
                if ($ip === '' || ($with_models && empty($emg_models[$r['model'] ?? '']))) {
                    continue;
                }
                foreach ($emg_subnets as $sn) {
                    if ($in_cidr($ip, $sn['cidr'])) {
                        $candidates[] = array(
                            'mac' => strtoupper($mac), 'ip' => $ip, 'model' => $r['model'], 'serial' => $r['serial'],
                            'subnet' => ($sn['num'] !== '' ? $sn['num'] . ' ' : '') . $sn['label'],
                            'sms_number' => $r['cust_number'], 'broken' => $r['broken'],
                            'errors' => $with_errors_mac[$mac] ?? 0,
                        );
                        break;
                    }
                }
            }
            $cnums = array();
            foreach ($candidates as $c) {
                if ($c['sms_number'] !== '' && ctype_digit($c['sms_number'])) {
                    $cnums[] = $c['sms_number'];
                }
            }
            // Ten sam helper co wyżej — brak drugiego SQL dla tych samych numerów w tym requeście.
            $cust_c = $customers_by_numbers($cnums);
            foreach ($candidates as &$c) {
                $c['customer_id'] = $cust_c[$c['sms_number']]['id'] ?? null;
                $c['customer_name'] = $cust_c[$c['sms_number']]['name'] ?? null;
                $c['search'] = mb_strtolower($c['mac'] . ' ' . $c['ip'] . ' ' . $c['model'] . ' ' . $c['subnet'] . ' ' . $c['serial'] . ' ' . ($c['customer_name'] ?? '') . ' ' . $c['sms_number'], 'UTF-8');
            }
            unset($c);
            // Najpierw dekodery z błędami w ostatnich zdarzeniach, potem uszkodzone w SMS.
            usort($candidates, function ($a, $b) {
                return [$b['errors'], (int) $b['broken']] <=> [$a['errors'], (int) $a['broken']] ?: strcmp($a['ip'], $b['ip']);
            });
            $emg_reason = $with_models
                ? trans('Kandydaci: dekodery z SMS SGT o modelu awaryjnym i adresie IP w podsieci awaryjnej. To założenie, nie dane z API.')
                : trans('API podaje tylko podsieć awaryjną (bez modeli). Kandydaci: wszyscy dekodery z SMS SGT w tej podsieci. To założenie, nie dane z API.');
        }

        // FEAT: korelacja dekoderów z lokalizacją fizyczną. Kolejność źródeł (pierwsze niepuste wygrywa):
        // 1) LibreNMS (tylko gdy enabled() — inaczej zero zapytań sieciowych),
        // 2) przełącznik LMS (macs -> nodes.netdev -> netdevices),
        // 3) adres klienta LMS (customer_id z SMS cust_number -> vaddresses).
        // Wynik ląduje w polach location/location_source wierszy i leci razem z $H do heavy-cache.json.
        $all_macs = array_values(array_unique(array_merge(
            array_map('strtolower', array_column($devices, 'mac')),
            array_map('strtolower', array_column($candidates, 'mac'))
        )));
        $macs_ok_all = array_values(array_filter($all_macs, function ($x) {
            return preg_match('/^[0-9a-f]{2}(:[0-9a-f]{2}){5}$/', $x);
        }));
        // Batch: jedno wywołanie getLocationsForMacs dla wszystkich MAC-ów naraz (nie per wiersz w pętli).
        $loc_lnms = array();
        if ($lnms->enabled() && $macs_ok_all) {
            $loc_lnms = $lnms->getLocationsForMacs($macs_ok_all, $iptv_force);
        }
        // Źródło 2: MAC -> node (węzeł klienta w LMS). Node ma własny adres (address_id -> addresses),
        // współrzędne GPS (longitude/latitude), klienta (ownerid) i przełącznik+port (netdev, port).
        // NIE wymagamy netdev — sam node wystarczy do lokalizacji (adres/GPS węzła).
        // SEC: bind IN ?, zero konkatenacji danych z zewnątrz do SQL.
        $loc_switch = array();
        $sw_by_mac = array();
        if ($macs_ok_all) {
            foreach ($DB->GetAll("SELECT lower(x.mac) AS mac, n.name AS node_name, n.port,
                    nd.name AS sw_name,
                    a.name AS addr_name, a.city, a.street, a.house, a.flat, a.zip,
                    n.longitude, n.latitude
                FROM macs x JOIN nodes n ON n.id = x.nodeid
                LEFT JOIN netdevices nd ON nd.id = n.netdev
                LEFT JOIN addresses a ON a.id = n.address_id
                WHERE lower(x.mac) IN ?", array($macs_ok_all)) ?: array() as $r) {
                // Lokalizacja = adres węzła (fallback: nazwa węzła) + miasto + ulica + kod (puste pomijamy).
                $base = trim((string) ($r['addr_name'] !== '' ? $r['addr_name'] : $r['node_name']));
                $street = trim((string) $r['street'] . ' ' . (string) $r['house']
                    . ($r['flat'] !== null && (string) $r['flat'] !== '' ? '/' . (string) $r['flat'] : ''));
                $parts = array_filter(array($base, trim((string) $r['city']), $street, trim((string) $r['zip'])), function ($p) {
                    return $p !== '';
                });
                $loc_switch[$r['mac']] = $parts ? implode(', ', $parts) : '';
                // Współrzędne GPS węzła: puste/null w LMS = brak — wtedy null (bez punktu na mapie).
                $sw_lat = $r['latitude'];   // latitude = lat
                $sw_lng = $r['longitude'];  // longitude = lng
                $sw_name = (string) $r['sw_name'];
                if ($sw_name !== '' && (int) $r['port'] > 0) {
                    $sw_name .= ' port ' . (int) $r['port'];
                }
                $sw_by_mac[$r['mac']] = array(
                    'switch' => $sw_name !== '' ? $sw_name : (string) $r['node_name'],
                    'address' => $loc_switch[$r['mac']],
                    'lat' => ($sw_lat !== null && $sw_lat !== '' && is_numeric($sw_lat)) ? (float) $sw_lat : null,
                    'lng' => ($sw_lng !== null && $sw_lng !== '' && is_numeric($sw_lng)) ? (float) $sw_lng : null,
                );
            }
        }
        // Źródło 3 (fallback): adres klienta LMS z customeraddressview (vaddresses nie ma customerid —
        // powiązanie klient↔adres jest w customer_addresses; customeraddressview daje gotowe full_address).
        // SEC: bind IN ? na intval'd id klientów.
        $loc_customer = array();
        $cust_ids = array_values(array_unique(array_filter(array_map('intval', array_merge(
            array_column($devices, 'customer_id'),
            array_column($candidates, 'customer_id')
        )))));
        if ($cust_ids) {
            foreach ($DB->GetAll("SELECT id AS customerid, full_address, address, city, zip FROM customeraddressview WHERE id IN ?", array($cust_ids)) ?: array() as $r) {
                $cid = (int) $r['customerid'];
                // full_address to gotowy string z widoku; gdy pusty — składamy z address + kod + miasto.
                $full = trim((string) $r['full_address']);
                if ($full === '') {
                    $parts = array_filter(array(
                        trim((string) $r['address']),
                        trim(trim((string) $r['zip'] . ' ' . (string) $r['city'])),
                    ), function ($p) {
                        return $p !== '';
                    });
                    $full = $parts ? implode(', ', $parts) : '';
                }
                // customeraddressview ma 1 wiersz na klienta (JOIN po type=1), więc pierwszy = jedyny.
                if (!isset($loc_customer[$cid]) || $loc_customer[$cid] === '') {
                    $loc_customer[$cid] = $full;
                }
            }
        }
        // Dopięcie lokalizacji do wierszy: pierwsze niepuste źródło wygrywa; location ląduje też w polu search (filtr q).
        $apply_location = function (&$row) use ($loc_lnms, $loc_switch, $loc_customer) {
            $m = strtolower((string) $row['mac']);
            $row['location'] = '';
            $row['location_source'] = null;
            $l = $loc_lnms[$m] ?? null;
            if ($l && ($l['location'] ?? '') !== '') {
                $extra = trim(($l['switch'] ?? '') . ' ' . ($l['port'] ?? ''));
                $row['location'] = $extra !== '' ? $l['location'] . ' (' . $extra . ')' : (string) $l['location'];
                $row['location_source'] = 'librenms';
            } elseif (!empty($loc_switch[$m])) {
                $row['location'] = $loc_switch[$m];
                $row['location_source'] = 'lms_switch';
            } elseif (!empty($row['customer_id']) && !empty($loc_customer[(int) $row['customer_id']])) {
                $row['location'] = $loc_customer[(int) $row['customer_id']];
                $row['location_source'] = 'customer';
            }
            if ($row['location'] !== '') {
                $row['search'] = trim($row['search'] . ' ' . mb_strtolower($row['location'], 'UTF-8'));
            }
        };
        foreach ($devices as &$d) {
            $apply_location($d);
        }
        unset($d);
        foreach ($candidates as &$c) {
            $apply_location($c);
        }
        unset($c);

        // FEAT(diag): widok „customers" — klienci problematyczni agregowani z gotowych wierszy
        // $devices (po dopięciu lokalizacji, stąd za $apply_location). Ląduje do $H i heavy-cache.json.
        $cust = IptvCustomers::fromDevices($devices);
        // Gotowe stringy do filtra q w szablonie (Smarty nie zna modyfikatora @implode).
        foreach ($cust['customers'] as &$cc) {
            $cc['macs_txt'] = implode(' ', $cc['macs']);
            $cc['subnets_txt'] = implode(' ', $cc['subnets']);
        }
        unset($cc);

        // FEAT: widoki map korelacji adresowej (loc_lms / loc_lnms) — punkty do mapy + wiersze tabeli.
        // Budowane tylko przy odbudowie $H (razem z location/location_source), stąd lecą do heavy-cache.json
        // jako $H['loc_lms'] / $H['loc_lnms']; przy $H z cache bierzemy je stamtąd.
        //
        // Mapa LMS: jeden punkt PER STB (tyle punktów ile dekoderów z lokalizacją).
        // Współrzędne bierzemy z node klienta (nodes.ownerid + longitude/latitude) — zarówno gdy MAC
        // siedzi w macs, jak i przez SMS cust_number -> customers. Jeśli klient nie ma node z GPS,
        // punktu nie ma, ale wiersz tabeli ma adres + TERYT (location_cities.ident) z adresu klienta.
        // SEC: bindy IN ?.
        $gps_by_customer = array(); // customer_id => ['lat','lng','node','switch']
        if ($cust_ids) {
            foreach ($DB->GetAll("SELECT n.ownerid, n.name AS node_name, n.longitude, n.latitude,
                    nd.name AS sw_name, n.port
                FROM nodes n LEFT JOIN netdevices nd ON nd.id = n.netdev
                WHERE n.ownerid IN ? AND n.longitude IS NOT NULL AND n.latitude IS NOT NULL
                ORDER BY n.id", array($cust_ids)) ?: array() as $r) {
                $cid = (int) $r['ownerid'];
                if (isset($gps_by_customer[$cid])) {
                    continue; // pierwszy node z GPS wystarczy
                }
                $sw = trim((string) $r['sw_name'] . ($r['sw_name'] !== '' && (int) $r['port'] > 0 ? ' port ' . (int) $r['port'] : ''));
                $gps_by_customer[$cid] = array(
                    'lat' => (float) $r['latitude'], 'lng' => (float) $r['longitude'],
                    'node' => (string) $r['node_name'], 'switch' => $sw,
                );
            }
        }
        // Adres klienta + TERYT miasta (fallback gdy brak node z GPS) — customer_addresses type=1 to adres klienta.
        $addr_by_customer = array(); // customer_id => ['address','teryt','city']
        if ($cust_ids) {
            foreach ($DB->GetAll("SELECT ca.customer_id, a.name AS addr_name, a.city, a.zip,
                    lc.ident AS teryt, lc.name AS teryt_name
                FROM customer_addresses ca
                JOIN addresses a ON a.id = ca.address_id
                LEFT JOIN location_cities lc ON lc.id = a.city_id
                WHERE ca.customer_id IN ? AND ca.type = 1", array($cust_ids)) ?: array() as $r) {
                $cid = (int) $r['customer_id'];
                $addr = trim((string) ($r['addr_name'] !== '' ? $r['addr_name'] : trim((string) $r['city'] . ' ' . (string) $r['zip'])));
                $addr_by_customer[$cid] = array(
                    'address' => $addr,
                    'teryt' => (string) ($r['teryt'] ?? ''),
                    'city' => (string) ($r['teryt_name'] !== '' ? $r['teryt_name'] : $r['city']),
                );
            }
        }
        $loc_lms_data = array('points' => array(), 'rows' => array());
        foreach ($devices as $d) {
            $cid = (int) ($d['customer_id'] ?? 0);
            if ($cid <= 0) {
                continue; // bez klienta LMS nie ma do czego przypiąć STB po stronie LMS
            }
            $m = strtolower($d['mac']);
            $sw = $sw_by_mac[$m] ?? null; // bezpośredni MAC węzła, gdy jest
            $gps = $gps_by_customer[$cid] ?? null;
            $addr = $addr_by_customer[$cid] ?? null;
            $loc_lms_data['rows'][] = array(
                'mac' => $d['mac'], 'ip' => $d['ip'], 'customer_name' => $d['customer_name'],
                'subnet' => $d['subnet'] ?? '',
                'switch' => $gps['switch'] ?? ($sw['switch'] ?? ''),
                'address' => $addr['address'] ?? ($sw['address'] ?? ''),
                'teryt' => $addr['teryt'] ?? '',
                'city' => $addr['city'] ?? '',
                'lat' => $gps['lat'] ?? ($sw['lat'] ?? null),
                'lng' => $gps['lng'] ?? ($sw['lng'] ?? null),
                'errors' => $d['errors'],
            );
            // Punkt per STB — tylko gdy mamy obie współrzędne (z node klienta albo z węzła po MAC).
            $lat = $gps['lat'] ?? ($sw['lat'] ?? null);
            $lng = $gps['lng'] ?? ($sw['lng'] ?? null);
            if ($lat !== null && $lng !== null) {
                $loc_lms_data['points'][] = array(
                    'lat' => $lat, 'lng' => $lng,
                    'label' => ($d['customer_name'] ?: $d['mac']) . ($addr['address'] ? ' — ' . $addr['address'] : ''),
                    'count' => (int) $d['errors'], 'macs' => array($d['mac']),
                    'switch' => $gps['switch'] ?? ($sw['switch'] ?? ''),
                    'address' => $addr['address'] ?? ($sw['address'] ?? ''),
                );
            }
        }

        // Widok LibreNMS: punkty = lokalizacje z GPS z getLocationsList (tylko gdy endpoint zwrócił dane),
        // has_gps=false gdy null — wtedy sama tabela (wiersze), bez punktów. LibreNMS tylko gdy enabled().
        // Wiersze = dekodery ze źródłem librenms; punkty agregują dekodery wg nazwy lokalizacji LibreNMS.
        $loc_lnms_data = array('points' => array(), 'rows' => array(), 'has_gps' => false);
        $lnms_locations = null;
        if ($lnms->enabled()) {
            $lnms_locations = $lnms->getLocationsList($iptv_force);
        }
        if (is_array($lnms_locations)) {
            $loc_lnms_data['has_gps'] = true;
        }
        $lnms_by_location = array();
        foreach ($devices as $d) {
            // Wiersze = wszystkie dekodery znalezione w FDB LibreNMS (mapa źródła sama w sobie),
            // niezależnie od location_source — priorytet librenms tylko w kolumnie „Lokalizacja”.
            $m = strtolower($d['mac']);
            $l = $loc_lnms[$m] ?? null;
            if (!is_array($l)) {
                continue;
            }
            $loc_name = (string) ($l['location'] ?? '');
            $sw_name = trim((string) ($l['switch'] ?? ''));
            $loc_lnms_data['rows'][] = array(
                'mac' => $d['mac'], 'ip' => $d['ip'], 'customer_name' => $d['customer_name'],
                'subnet' => $d['subnet'] ?? '',
                'switch' => $sw_name, 'port' => (string) ($l['port'] ?? ''),
                'location' => $loc_name, 'errors' => $d['errors'],
            );
            if ($loc_name === '') {
                continue;
            }
            if (!isset($lnms_by_location[$loc_name])) {
                $lnms_by_location[$loc_name] = array('count' => 0, 'macs' => array(), 'switches' => array());
            }
            // count = suma błędów dekoderów w tej lokalizacji (kolor/rozmiar punktu na mapie).
            $lnms_by_location[$loc_name]['count'] += (int) $d['errors'];
            if ($d['errors'] > 0) {
                $lnms_by_location[$loc_name]['macs'][] = $d['mac'];
            }
            if ($sw_name !== '' && !in_array($sw_name, $lnms_by_location[$loc_name]['switches'], true)) {
                $lnms_by_location[$loc_name]['switches'][] = $sw_name;
            }
        }
        // Punkty tylko dla lokalizacji, które mają współrzędne GPS w LibreNMS (i mają dekodery z błędami).
        if (is_array($lnms_locations)) {
            foreach ($lnms_by_location as $loc_name => $g) {
                if (!isset($lnms_locations[$loc_name])) {
                    continue;
                }
                $loc_lnms_data['points'][] = array(
                    'lat' => (float) $lnms_locations[$loc_name]['lat'],
                    'lng' => (float) $lnms_locations[$loc_name]['lng'],
                    'label' => $loc_name, 'count' => $g['count'],
                    'macs' => $g['macs'], 'switches' => $g['switches'],
                );
            }
        }

        // FEAT(diag): widok „flaps" — eventlog portów LibreNMS (ostatnie 24 h) skorelowany z liczbą
        // dekoderów z błędami podłączonych do danego switcha (wiersze loc_lnms per switch).
        // Tylko gdy LibreNMS włączone — inaczej zero zapytań sieciowych.
        $flaps = array();
        if ($lnms->enabled()) {
            $port_events = $lnms->getRecentPortEvents(24, $iptv_force);
            // Indeks: switch (hostname z FDB, małe litery) => liczba dekoderów Z BŁĘDAMI na tym switchu.
            $stb_err_by_switch = array();
            foreach ($loc_lnms_data['rows'] as $r) {
                $sw = mb_strtolower(trim((string) ($r['switch'] ?? '')));
                if ($sw === '') {
                    continue;
                }
                if (!isset($stb_err_by_switch[$sw])) {
                    $stb_err_by_switch[$sw] = 0;
                }
                if ((int) ($r['errors'] ?? 0) > 0) {
                    $stb_err_by_switch[$sw]++;
                }
            }
            foreach ($port_events as $port_ev) {
                $host = mb_strtolower(trim((string) ($port_ev['hostname'] ?? '')));
                $flaps[] = array(
                    'ts' => (int) ($port_ev['ts'] ?? 0),
                    'hostname' => (string) ($port_ev['hostname'] ?? ''),
                    'port' => (string) (($port_ev['ifName'] ?? '') !== '' ? $port_ev['ifName'] : '#' . ($port_ev['port'] ?? '')),
                    'type' => (string) ($port_ev['type'] ?? ''), // up | down | flap
                    'stb_errors' => $host !== '' ? ($stb_err_by_switch[$host] ?? 0) : 0,
                );
            }
            // Limit tego, co leci do heavy-cache.json: max 1000 najnowszych zdarzeń
            // (EVENTLOG_LIMIT=5000 w IptvLibrenms to za dużo na plik cache).
            usort($flaps, function ($a, $b) {
                return (int) $b['ts'] <=> (int) $a['ts'];
            });
            $flaps = array_slice($flaps, 0, 1000);
        }

        // FEAT(port-level): diagnostyka portów LibreNMS — statystyki portów, flapy 24 h/7 d, syslog link
        // up/down, FDB per MAC. Hosty = switche, do których podłączone są dekodery z błędami (FDB LibreNMS).
        $ports_rows = array();
        $portstats = array();
        $flaps_by_host = array(24 => array(), 168 => array());
        $syslog_by_host = array();
        $fdb_by_mac = array();
        if ($lnms->enabled()) {
            $port_hosts = array();
            foreach ($loc_lnms_data['rows'] as $r) {
                $sw = mb_strtolower(trim((string) ($r['switch'] ?? '')));
                if ($sw !== '') {
                    $port_hosts[$sw] = true;
                }
            }
            $port_hosts = array_keys($port_hosts);
            if ($port_hosts) {
                $portstats = $lnms->getPortStatsForDevices($port_hosts, $iptv_force);
                $flaps_by_host = array(
                    24 => $lnms->getPortFlaps($port_hosts, 24, $iptv_force),
                    168 => $lnms->getPortFlaps($port_hosts, 168, $iptv_force),
                );
                $syslog_by_host = $lnms->getPortSyslog($port_hosts, 24, $iptv_force);
                if ($macs_ok_all) {
                    $fdb_by_mac = $lnms->getFdbDetailForMacs($macs_ok_all, $iptv_force);
                }
            }
        }
        // Indeksy do joinu: host|ifName => stats, host|port_id|okno => liczba flapów.
        $stats_idx = array();
        $flaps_idx = array();
        $stb_on_port = array();
        foreach ($loc_lnms_data['rows'] as $r) {
            $k = mb_strtolower((string) ($r['switch'] ?? '')) . '|' . mb_strtolower((string) ($r['port'] ?? ''));
            $stb_on_port[$k] = ($stb_on_port[$k] ?? 0) + 1;
        }
        foreach ($portstats as $host => $st) {
            if (!is_array($st) || !isset($st['ports']) || !is_array($st['ports'])) {
                continue;
            }
            foreach ($st['ports'] as $p) {
                $p['host'] = $host;
                $stats_idx[$host . '|' . mb_strtolower((string) $p['ifName'])] = $p;
            }
            foreach (array(24, 168) as $h) {
                $fl = $flaps_by_host[$h][$host]['by_port'] ?? array();
                foreach ($fl as $pid => $agg) {
                    $flaps_idx[$host . '|' . (int) $pid . '|' . $h] = (int) $agg['count'];
                }
            }
        }
        // Indeks syslog: host => wszystkie sufiksy znormalizowanego portu (np. "1.22" i "22"),
        // żeby best-effort dopiąć "Port 1:22" z sysloga do ifName typu "eth1/0/22".
        $port_key = function ($s) {
            return trim((string) preg_replace('/[^0-9]+/', '.', mb_strtolower(trim((string) $s))), '.');
        };
        $syslog_idx = array(); // 'host|suffix' => ostatni event
        foreach ($syslog_by_host as $host => $sl) {
            if (!is_array($sl) || !isset($sl['events']) || !is_array($sl['events'])) {
                continue;
            }
            foreach ($sl['events'] as $sys_ev) {
                $pk = $port_key($sys_ev['port'] ?? '');
                if ($pk === '') {
                    continue;
                }
                $groups = explode('.', $pk);
                $n = count($groups);
                for ($i = 0; $i < $n; $i++) {
                    $k = $host . '|' . implode('.', array_slice($groups, $i));
                    if (!isset($syslog_idx[$k]) || (int) $sys_ev['ts'] > (int) ($syslog_idx[$k]['ts'] ?? 0)) {
                        $syslog_idx[$k] = $sys_ev;
                    }
                }
            }
        }
        // Ostatni link event dla portu: dokładny klucz ifName, potem sufiksy (2 grupy, 1 grupa).
        $syslog_for_port = function ($host, $ifName) use ($syslog_idx, $port_key) {
            $a = $port_key($ifName);
            if ($a === '') {
                return null;
            }
            $ag = explode('.', $a);
            $cands = array($a);
            if (count($ag) >= 2) {
                $cands[] = implode('.', array_slice($ag, -2));
            }
            $cands[] = end($ag);
            foreach ($cands as $suffix) {
                $k = $host . '|' . $suffix;
                if (isset($syslog_idx[$k])) {
                    return $syslog_idx[$k];
                }
            }
            return null;
        };
        $link_txt = function ($lk) {
            if (!$lk) {
                return '';
            }
            $t = $lk['port'] . ' ' . $lk['state'];
            if (!empty($lk['speed'])) {
                $t .= ', ' . (int) $lk['speed'] . 'Mbps';
            }
            if (!empty($lk['duplex'])) {
                $t .= ' ' . $lk['duplex'];
            }
            return $t;
        };
        $speed_txt = function ($bps) {
            $bps = (int) $bps;
            if ($bps >= 1000000000) {
                return round($bps / 1000000000) . ' Gbps';
            }
            if ($bps >= 1000000) {
                return round($bps / 1000000) . ' Mbps';
            }
            if ($bps > 0) {
                return round($bps / 1000) . ' kbps';
            }
            return '';
        };
        // Wiersze widoku „Porty”: tylko porty problematyczne (błędy liczników, flapy 7 d, albo admin-up/oper-down).
        foreach ($stats_idx as $p) {
            $host = (string) $p['host'];
            $ifn = (string) $p['ifName'];
            $in_e = (int) $p['in_errors'];
            $out_e = (int) $p['out_errors'];
            $pid = (int) $p['port_id'];
            $fl24 = (int) ($flaps_idx[$host . '|' . $pid . '|24'] ?? 0);
            $fl7 = (int) ($flaps_idx[$host . '|' . $pid . '|168'] ?? 0);
            $oper = (string) $p['oper'];
            $admin = (string) $p['admin'];
            $problem = ($in_e + $out_e) > 0 || $fl7 > 0 || ($admin === 'up' && $oper !== '' && $oper !== 'up');
            if (!$problem) {
                continue;
            }
            $lk = $syslog_for_port($host, $ifn);
            $ports_rows[] = array(
                'switch' => $host,
                'port' => $ifn,
                'alias' => (string) $p['alias'],
                'oper' => $oper,
                'admin' => $admin,
                'speed_txt' => $speed_txt($p['speed']),
                'duplex' => (string) $p['duplex'],
                // płaskie pole dla Smarty 4.6 (brak zagnieżdżonych inline {if} w szablonie)
                'speed_duplex' => trim($speed_txt($p['speed']) . ($p['duplex'] !== '' ? ' ' . $p['duplex'] : '')),
                'in_errors' => $in_e,
                'out_errors' => $out_e,
                'errors' => $in_e + $out_e,
                'flaps_24h' => $fl24,
                'flaps_7d' => $fl7,
                'last_change' => (string) $p['last_change'],
                'last_link_ts' => $lk ? (int) $lk['ts'] : 0,
                'last_link_txt' => $link_txt($lk),
                'stb' => (int) ($stb_on_port[$host . '|' . mb_strtolower($ifn)] ?? 0),
                'search' => mb_strtolower($host . ' ' . $ifn . ' ' . $p['alias'] . ' ' . $oper . ($lk ? ' ' . ($lk['msg'] ?? '') : ''), 'UTF-8'),
            );
        }
        usort($ports_rows, function ($a, $b) {
            return [$b['errors'], $b['flaps_7d']] <=> [$a['errors'], $a['flaps_7d']]
                ?: strcmp($a['switch'] . ' ' . $a['port'], $b['switch'] . ' ' . $b['port']);
        });
        // Kolumny port-level per wiersz STB w loc_lnms: join MAC -> FDB -> port -> stats/flapy/syslog.
        foreach ($loc_lnms_data['rows'] as $i => $r) {
            $host = mb_strtolower((string) ($r['switch'] ?? ''));
            $ifn = mb_strtolower((string) ($r['port'] ?? ''));
            $p = $stats_idx[$host . '|' . $ifn] ?? null;
            $pid = $p ? (int) $p['port_id'] : 0;
            $lk = $p ? $syslog_for_port($host, (string) $p['ifName']) : null;
            $fdb = $fdb_by_mac[strtolower((string) $r['mac'])] ?? null;
            $loc_lnms_data['rows'][$i]['port_errors'] = $p ? (int) $p['in_errors'] + (int) $p['out_errors'] : 0;
            $loc_lnms_data['rows'][$i]['port_flaps24'] = $pid ? (int) ($flaps_idx[$host . '|' . $pid . '|24'] ?? 0) : 0;
            $loc_lnms_data['rows'][$i]['port_oper'] = $p ? (string) $p['oper'] : '';
            $loc_lnms_data['rows'][$i]['last_link_ts'] = $lk ? (int) $lk['ts'] : 0;
            $loc_lnms_data['rows'][$i]['last_link_txt'] = $link_txt($lk);
            $loc_lnms_data['rows'][$i]['fdb_multi'] = $fdb && !empty($fdb['multi']);
        }

        $broken_n = count(array_filter($devices, function ($d) {
            return $d['broken'];
        }));
        $hints_extra = array();
        if ($broken_n > 0) {
            $hints_extra[] = sprintf(trans('%d dekoderów z błędami ma w SMS oznaczenie „uszkodzony". Rozważ ich wymianę.'), $broken_n);
        }
        $many_groups = count(array_filter($devices, function ($d) {
            return count($d['groups']) >= 5;
        }));
        if ($many_groups > 0) {
            $hints_extra[] = sprintf(
                trans('%d dekoderów zgłasza błędy w co najmniej 5 różnych grupach multicast. Błędy w wielu kanałach naraz wskazują raczej na dekoder lub łącze klienta niż na jeden kanał. Zacznij od tabeli dekoderów.'),
                $many_groups
            );
        }

        $H = array(
            'devices' => $devices,
            'candidates' => $candidates,
            'emg_reason' => $emg_reason,
            'hints_extra' => $hints_extra,
            'loc_lms' => $loc_lms_data,
            'loc_lnms' => $loc_lnms_data,
            // FEAT(diag): klienci problematyczni + flapy portów lecą razem z $H do heavy-cache.json.
            'customers' => $cust['customers'],
            'customers_stats' => $cust['stats'],
            'flaps' => $flaps,
            // FEAT(port-level): wiersze widoku „Porty” lecą razem z $H do heavy-cache.json.
            'ports' => $ports_rows,
            'devices_events' => count($ev['events']),
            'devices_matched' => count(array_filter($devices, function ($d) {
                return $d['customer_id'] !== null;
            })),
            'devices_in_sms' => count(array_filter($devices, function ($d) {
                return $d['in_sms'];
            })),
            'broken_count' => $broken_n,
            'customers_count' => count(array_unique(array_filter(array_column($devices, 'sms_number')))),
            'devices_error' => $ev['error'],
        );
        // Zapis atomowy, 0600 — plik zawiera dane klientów (tak jak pozostałe pliki storage pluginu).
        if (is_dir(dirname($iptv_heavy_file))) {
            $tmp = $iptv_heavy_file . '.' . getmypid() . '.tmp';
            if (file_put_contents($tmp, json_encode(array('fetched' => $now, 'data' => $H))) !== false) {
                @chmod($tmp, 0600);
                @rename($tmp, $iptv_heavy_file);
            } else {
                @unlink($tmp);
            }
        }
        }
        if ($heavy_lock !== false) {
            flock($heavy_lock, LOCK_UN);
            fclose($heavy_lock);
        }
    }
    $devices = $H['devices'] ?? array();
    $candidates = $H['candidates'] ?? array();
    if ($H !== null && !empty($H['hints_extra'])) {
        $hints = array_merge($hints, $H['hints_extra']);
    }

    // FEAT(diag): timeline 24 h per MAC (sparkline SVG + podsumowanie trendu) — tylko w widoku devices.
    // PERF: IptvMetrics czyta history.json/events.json raz na request (cache per-request w readJson),
    // więc pętla po MAC-ach nie mnoży odczytów plików.
    $timelines = array();
    if ($mode === 'devices') {
        foreach ($devices as $i => $d) {
            $series = IptvTimeline::seriesForMac($client, $d['mac'], 24);
            // Timeline doklejamy bezpośrednio do wiersza — Smarty 4 nie lubi indeksowania
            // $iptv.timelines[$d.mac] w {assign}/{if} inline.
            $devices[$i]['tl'] = array(
                'svg' => IptvTimeline::sparklineSvg($series),
                'svg_big' => IptvTimeline::sparklineSvg($series, 480, 64),
                'summary' => IptvTimeline::summary($series),
            );
        }
    }

    // Grupowanie map (?group=...) liczymy zawsze z wierszy $H — także gdy $H przyszedł z cache
    // (stary cache nie ma kluczy groups/group_points). Bez tego grupowanie "nie działało" przy cache.
    $iptv_group = in_array($_GET['group'] ?? '', array('switch', 'subnet', 'location'), true) ? $_GET['group'] : '';
    $build_map_groups = function (array $rows, $group) {
        $out = array();
        foreach ($rows as $r) {
            if ($group === 'switch') {
                $key = (string) ($r['switch'] ?? '');
            } elseif ($group === 'subnet') {
                $key = (string) ($r['subnet'] ?? '');
            } else {
                $key = (string) ($r['location'] ?? ($r['city'] ?? ''));
            }
            $label = $key !== '' ? $key : '—';
            if (!isset($out[$key])) {
                $out[$key] = array('key' => $key, 'label' => $label, 'errors' => 0, 'stb' => 0, 'macs' => array(), 'macs_txt' => '', 'lat' => null, 'lng' => null);
            }
            $out[$key]['errors'] += (int) $r['errors'];
            $out[$key]['stb']++;
            $out[$key]['macs'][] = $r['mac'];
            if ($out[$key]['lat'] === null && isset($r['lat'], $r['lng']) && $r['lat'] !== null && $r['lng'] !== null) {
                $out[$key]['lat'] = (float) $r['lat'];
                $out[$key]['lng'] = (float) $r['lng'];
            }
        }
        $points = array();
        foreach ($out as $g) {
            if ($g['lat'] === null || $g['lng'] === null) {
                continue;
            }
            $points[] = array('lat' => $g['lat'], 'lng' => $g['lng'], 'label' => $g['label'], 'count' => $g['errors'], 'macs' => array_slice($g['macs'], 0, 20));
        }
        usort($out, function ($a, $b) {
            return $b['errors'] <=> $a['errors'];
        });
        $out = array_values($out);
        foreach ($out as &$g) {
            $g['macs_txt'] = implode(', ', array_slice($g['macs'], 0, 20));
        }
        unset($g);
        return array('groups' => $out, 'points' => $points);
    };
    $loc_lms_view = $H['loc_lms'] ?? array('points' => array(), 'rows' => array(), 'groups' => array(), 'group_points' => array());
    $loc_lnms_view = $H['loc_lnms'] ?? array('points' => array(), 'rows' => array(), 'has_gps' => false, 'groups' => array(), 'group_points' => array());
    if ($iptv_group !== '') {
        $g1 = $build_map_groups($loc_lms_view['rows'], $iptv_group);
        $loc_lms_view['groups'] = $g1['groups'];
        $loc_lms_view['group_points'] = $g1['points'];
        // loc_lnms rows nie mają lat/lng — doklejamy z points per MAC.
        $lnms_pts_by_mac = array();
        foreach ($loc_lnms_view['points'] as $p) {
            foreach ($p['macs'] as $mm) {
                $lnms_pts_by_mac[$mm] = $p;
            }
        }
        $lnms_rows_gps = array();
        foreach ($loc_lnms_view['rows'] as $r) {
            $p = $lnms_pts_by_mac[$r['mac']] ?? null;
            $r['lat'] = $p['lat'] ?? null;
            $r['lng'] = $p['lng'] ?? null;
            $lnms_rows_gps[] = $r;
        }
        $g2 = $build_map_groups($lnms_rows_gps, $iptv_group);
        $loc_lnms_view['groups'] = $g2['groups'];
        $loc_lnms_view['group_points'] = $g2['points'];
    }

    // Podsumowanie dla NOC: tylko to, co wymaga reakcji. Progi w src/IptvAlerts.php (z historii migawek).
    // PERF: usable() raz na render (do zmiennej), expectedShares() raz dla obu prefiksów —
    // logika zgodna z prywatnymi metodami IptvAlerts, policzona jeden raz zamiast w każdym wywołaniu.
    $usable = array();
    foreach ($history as $snap) {
        $t = (int) ($snap['v']['total_errors'] ?? 0);
        if ($t > 0 && $t <= IptvAlerts::threshold('max_usable_total', IptvAlerts::MAX_USABLE_TOTAL)) {
            $usable[] = $snap;
        }
    }
    $baseline_ok = $history
        && ($now - (int) $history[0]['t']) >= IptvAlerts::threshold('min_baseline_hours', IptvAlerts::MIN_BASELINE_HOURS) * 3600
        && count($usable) >= 36;
    $usable_totals = array();
    foreach ($usable as $snap) {
        $usable_totals[] = (int) $snap['v']['total_errors'];
    }
    $normal = array(
        'median' => (int) IptvAlerts::median($usable_totals),
        'low' => (int) IptvAlerts::percentile($usable_totals, 0.10),
        'high' => (int) IptvAlerts::percentile($usable_totals, 0.90),
    );
    $expected_shares = array();
    foreach (array('subnet:', 'stream:') as $sh_prefix) {
        $sh_keys = array();
        foreach ($usable as $snap) {
            foreach ($snap['v'] as $k => $v) {
                if (strpos($k, $sh_prefix) === 0) {
                    $sh_keys[$k] = true;
                }
            }
        }
        $shares = array();
        foreach (array_keys($sh_keys) as $k) {
            $vals = array();
            foreach ($usable as $snap) {
                $vals[] = (int) ($snap['v'][$k] ?? 0) / (int) $snap['v']['total_errors'];
            }
            $shares[$k] = IptvAlerts::median($vals);
        }
        $expected_shares[$sh_prefix] = $shares;
    }
    $prev_snap = null;
    for ($i = count($history) - 1; $i >= 0; $i--) {
        if ($now - (int) $history[$i]['t'] >= IptvAlerts::threshold('prev_min_age', IptvAlerts::PREV_MIN_AGE)) {
            $prev_snap = $history[$i];
            break;
        }
    }
    // Jak IptvAlerts::excess(), ale na precomputowanych udziałach i poprzedniej migawce.
    $excess = function (array $current, $total, $prefix, $min, $mult, $add) use ($expected_shares, $prev_snap) {
        $shares = $expected_shares[$prefix];
        $prev_total = $prev_snap ? (int) ($prev_snap['v']['total_errors'] ?? 0) : 0;
        $out = array();
        foreach ($current as $key => $errors) {
            $share = $shares[$prefix . $key] ?? 0;
            $expected = $share * $total;
            if ($errors < $min || $errors < $mult * $expected + $add) {
                continue;
            }
            $persisted = false;
            if ($prev_snap && $prev_total > 0) {
                $pe = (int) ($prev_snap['v'][$prefix . $key] ?? 0);
                $persisted = $pe >= $min && $pe >= $mult * $share * $prev_total + $add;
            }
            $out[] = array('key' => $key, 'errors' => $errors, 'expected' => $expected, 'ratio' => $errors / max(1.0, $expected), 'persisted' => $persisted);
        }
        usort($out, function ($a, $b) {
            return [(int) $b['persisted'], $b['errors']] <=> [(int) $a['persisted'], $a['errors']];
        });
        return $out;
    };

    $alerts = array();
    $spike = array('level' => null, 'median' => 0, 'ratio' => 0);
    $subnet_alerts = array();
    $stream_alerts = array();
    // Indeks asocjacyjny etykiet podsieci (zamiast pętli po wszystkich podsieciach dla każdego alertu).
    $subnet_label_by_cidr = array();
    foreach ($subnets as $sn) {
        $subnet_label_by_cidr[$sn['cidr']] = ($sn['num'] !== '' ? $sn['num'] . ' ' : '') . $sn['label'];
    }
    if ($baseline_ok) {
        $spike = IptvAlerts::totalSpike($history, $data['total_errors']);
        if ($spike['level'] !== null) {
            $alerts[] = array(
                'level' => $spike['level'] === 'bad' ? 'bad' : 'warn', 'view' => 'subnets', 'q' => '',
                'text' => sprintf(
                    trans('Skok sumy błędów: %d, czyli %s razy więcej niż mediana z ostatniej godziny (%d). Jeśli rośnie we wszystkich podsieciach naraz, szukaj wspólnej przyczyny lub błędu licznika SGT.'),
                    $data['total_errors'], round($spike['ratio'], 1), $spike['median']
                ),
            );
        }
        $cur = array();
        foreach ($subnets as $sn) {
            $cur[$sn['cidr']] = $sn['errors'];
        }
        foreach (array_slice($excess($cur, $data['total_errors'], 'subnet:', 10, 2, 3), 0, 3) as $a) {
            $subnet_alerts[] = $a;
            $alerts[] = array(
                'level' => $a['persisted'] ? 'bad' : 'warn', 'view' => 'subnets', 'q' => $a['key'],
                'text' => sprintf(
                    $a['persisted'] ? trans('Podsieć %s: %d błędów, %s razy więcej niż zwykle, od co najmniej 2 odczytów.')
                        : trans('Podsieć %s: %d błędów, %s razy więcej niż zwykle. Obserwuj.'),
                    $subnet_label_by_cidr[$a['key']] ?? $a['key'], $a['errors'], round($a['ratio'], 1)
                ),
            );
        }
        $cur = array();
        foreach ($streams as $st) {
            $cur[$st['group']] = $st['errors'];
        }
        foreach (array_slice($excess($cur, $data['total_errors'], 'stream:', 40, 3, 3), 0, 2) as $a) {
            if ($a['persisted']) {
                $stream_alerts[] = $a;
                $alerts[] = array(
                    'level' => 'warn', 'view' => 'streams', 'q' => $a['key'],
                    'text' => sprintf(trans('Grupa %s: %d błędów, %s razy więcej niż zwykle, od co najmniej 2 odczytów. Sprawdź źródło tego kanału.'), $a['key'], $a['errors'], round($a['ratio'], 1)),
                );
            }
        }
    }
    $heavy_ready = $H !== null;
    foreach ($emg_subnets as $sn) {
        $dur = IptvAlerts::emergencyDuration($history, 'subnet_emg:' . $sn['cidr'], $now);
        $mins = intdiv($dur['seconds'], 60);
        $dur_txt = $dur['seconds'] > 0 ? ($dur['full'] ? sprintf(trans('Trwa co najmniej %d h.'), intdiv($mins, 60))
            : sprintf(trans('Trwa %d h %d min.'), intdiv($mins, 60), $mins % 60)) : '';
        $cand_txt = $heavy_ready
            ? sprintf(trans('API nie podaje MAC, kandydatów jest %d.'), count($candidates))
            : trans('API nie podaje MAC. Kandydatów szukaj w widoku „Awarie".');
        $alerts[] = array(
            'level' => 'warn', 'view' => 'emg', 'q' => '',
            'text' => sprintf(
                trans('Dekoder w stanie awaryjnym: %d, podsieć %s, modele: %s. %s %s'),
                $sn['emergency'], $subnet_label_by_cidr[$sn['cidr']] ?? $sn['cidr'],
                $emg_models ? implode(', ', array_keys($emg_models)) : '-', $cand_txt, $dur_txt
            ),
        );
    }
    // FEAT(diag): top-3 najgorsze podsieci wg health score na podsumowaniu. Pozycja informacyjna, nie zmienia statusu:
    // health jest względny, więc najgorsza podsieć ma zawsze >= 50. O statusie decydują progi z historii.
    foreach ($worst_subnets as $sn) {
        $alerts[] = array(
            'level' => 'info', 'view' => 'subnets', 'q' => $sn['cidr'],
            'text' => sprintf(
                trans('Podsieć %s — health %d/100: %d błędów, awaria: %d, Δ: %s.'),
                ($subnet_label_by_cidr[$sn['cidr']] ?? $sn['cidr']) . ' (' . $sn['cidr'] . ')',
                $sn['health'], $sn['errors'], $sn['emergency'],
                $sn['delta'] === null ? '—' : ($sn['delta'] > 0 ? '+' . $sn['delta'] : (string) $sn['delta'])
            ),
        );
    }
    // Dekodery z dużą liczbą błędów w jednym odczycie. Progi 3 odczytów lub 5 grup dawały stały szum (15 z 104 dekoderów).
    // Pozycja informacyjna: nie zmienia koloru statusu.
    $heavy_devices = count(array_filter($devices, function ($d) {
        return $d['errors'] >= 20;
    }));
    if ($heavy_devices > 0) {
        $alerts[] = array(
            'level' => 'info', 'view' => 'devices', 'q' => '',
            'text' => sprintf(trans('Dekoderów z co najmniej 20 błędami w jednym odczycie: %d. To raczej problem dekodera lub łącza klienta niż kanału.'), $heavy_devices),
        );
    }
    $red = ($spike['level'] === 'bad') || count(array_filter($subnet_alerts, function ($a) {
        return $a['persisted'];
    })) > 0;
    if ($red) {
        $status = 'red';
        $status_text = trans('Wymaga reakcji.');
    } elseif (count(array_filter($alerts, function ($a) {
        return $a['level'] !== 'info';
    })) > 0) {
        $status = 'yellow';
        $status_text = trans('Są pozycje do sprawdzenia.');
    } elseif (!$baseline_ok) {
        $status = 'gray';
        $status_text = trans('Za mało historii (mniej niż 6 h) do oceny progów. Alarmy z progów włączą się po zebraniu historii.');
    } else {
        $status = 'green';
        $status_text = trans('Brak anomalii. Szum w normie.');
    }

    $view += array(
        'status' => $status,
        'status_text' => $status_text,
        'alerts' => $alerts,
        'baseline_ok' => $baseline_ok,
        'normal' => $normal,
        'subnets_alert_count' => count($subnet_alerts),
        'streams_alert_count' => count($stream_alerts),
        'heavy_devices' => $heavy_devices,
        // Podsumowanie: czy są dane szczegółowe i ile mają minut (null = brak lub starsze niż IPTV_HEAVY_MAX_AGE).
        'heavy_ready' => $heavy_ready,
        'heavy_age_min' => !$heavy && $heavy_ready ? intdiv($now - (int) $heavy_cache['fetched'], 60) : null,
        'total_spark' => $spark('total_errors', $data['total_errors']),
        'devices' => $devices,
        'emergency_candidates' => $candidates,
        'emergency_candidates_reason' => $H['emg_reason'] ?? '',
        // FEAT(diag): widok „customers" (klienci problematyczni) i „flaps" (eventlog portów LibreNMS).
        'customers' => $H['customers'] ?? array(),
        'customers_stats' => $H['customers_stats'] ?? array('total_customers_with_errors' => 0, 'total_multi_stb' => 0),
        'flaps' => $H['flaps'] ?? array(),
        // FEAT(port-level): widok „Porty” (problematyczne porty per switch z LibreNMS).
        'ports' => $H['ports'] ?? array(),
        'ports_count' => count($H['ports'] ?? array()),
        // Mapy korelacji adresowej (kontrakt dla szablonu: $iptv.loc_lms.points/.rows, $iptv.loc_lnms.points/.rows/.has_gps).
        'group' => $iptv_group,
        'loc_lms' => $loc_lms_view,
        'loc_lnms' => $loc_lnms_view,
        'librenms_on' => $lnms->enabled(),
        'devices_events' => $H['devices_events'] ?? 0,
        'devices_count' => count($devices),
        'devices_matched' => $H['devices_matched'] ?? 0,
        'devices_in_sms' => $H['devices_in_sms'] ?? 0,
        'sms_available' => $stb['available'],
        'sms_error' => $stb['error'],
        'broken_count' => $H['broken_count'] ?? 0,
        'customers_count' => $H['customers_count'] ?? 0,
        'devices_error' => $H['devices_error'] ?? null,
        'hints' => $hints,
        'total_errors' => $data['total_errors'],
        'total_emergency' => $emergency_total,
        'total_errors_delta' => $delta('total_errors', $data['total_errors']),
        // FEAT(diag): DoD dla kafelka total_errors (klucz total_errors); null = brak migawki sprzed 24 h.
        'total_errors_dod' => IptvDod::compare($history, 'total_errors', $now),
        'subnets_with_errors' => $with_err,
        'subnets_total' => count($subnets),
        'streams_with_errors' => count(array_filter($streams, function ($s) {
            return $s['errors'] > 0;
        })),
        'streams_total' => count($streams),
        'models' => $models,
        'subnets' => $subnets,
        'streams' => $streams,
        'worst_subnets' => $worst_subnets,
        'max_model' => max(1, max(array_column($models, 'errors') ?: array(1))),
        'max_subnet' => $max_subnet,
        'max_stream' => max(1, max(array_column($streams, 'errors') ?: array(1))),
        'insights' => $insights,
    );
}

// Eksport CSV — tylko POST z tokenem CSRF (zweryfikowane na górze; GET na action=csv dostał 405).
if ($iptv_action === 'csv' && $data !== null) {
    $table = in_array($iptv_table, array('subnets', 'devices', 'streams', 'models', 'emg'), true) ? $iptv_table : 'subnets';
    $out_rows = array();
    $fmt = function ($d) {
        return $d === null ? '' : $d;
    };
    if ($table === 'devices') {
        $head = array('MAC', 'IP', 'Model', 'Serial', 'Podsieć', 'Lokalizacja', 'Błędy (max)', 'Zdarzeń', 'Grupy multicast', 'Ostatnio', 'Klient LMS', 'Nr SMS', 'Uszkodzony w SMS', 'Wartość odstająca');
        foreach ($view['devices'] as $r) {
            $out_rows[] = array($r['mac'], $r['ip'], $r['model'], $r['serial'], $r['subnet'], $r['location'] ?? '', $r['errors'], $r['events'], implode(' ', $r['groups']), $r['ts'] ? date('Y-m-d H:i:s', $r['ts']) : '', $r['customer_name'] ?? '', $r['sms_number'], $r['broken'] ? 'tak' : '', $r['anomaly'] ?: '');
        }
    } elseif ($table === 'emg') {
        // FEAT: eksport CSV także dla widoku awarii (kandydaci).
        $head = array('MAC', 'IP', 'Model', 'Serial', 'Podsieć', 'Lokalizacja', 'Błędy', 'Nr SMS', 'Uszkodzony w SMS', 'Klient LMS');
        foreach ($view['emergency_candidates'] as $r) {
            $out_rows[] = array($r['mac'], $r['ip'], $r['model'], $r['serial'], $r['subnet'], $r['location'] ?? '', $r['errors'], $r['sms_number'], $r['broken'] ? 'tak' : '', $r['customer_name'] ?? '');
        }
    } elseif ($table === 'streams') {
        $head = array('Grupa', 'Błędy', 'Zmiana (Δ)');
        foreach ($view['streams'] as $r) {
            $out_rows[] = array($r['group'], $r['errors'], $fmt($r['delta']));
        }
    } elseif ($table === 'models') {
        $head = array('Model', 'Błędy', 'Udział %', 'Zarejestrowane', 'Stawka błędów %', 'Awarie', 'Zmiana (Δ)');
        foreach ($view['models'] as $r) {
            $out_rows[] = array($r['name'], $r['errors'], $r['share'], $r['registered'], $r['rate'] ?? '', $r['emergency'], $fmt($r['delta']));
        }
    } else {
        $table = 'subnets';
        $head = array('Nr', 'Lokalizacja', 'Podsieć', 'Błędy', 'Awarie', 'Zmiana (Δ)');
        foreach ($view['subnets'] as $r) {
            $out_rows[] = array($r['num'], $r['label'], $r['cidr'], $r['errors'], $r['emergency'], $fmt($r['delta']));
        }
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="iptv-' . $table . '-' . date('Ymd-Hi', (int) $view['fetched']) . '.csv"');
    $fh = fopen('php://output', 'w');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, $head, ';', '"', '');
    // Wartości zaczynające się od = + - @ mogą być wykonane jako formuła w arkuszu. Dopisz apostrof.
    $safe = function ($v) {
        return is_string($v) && $v !== '' && strpos("=+-@\t\r", $v[0]) !== false ? "'" . $v : $v;
    };
    foreach ($out_rows as $r) {
        fputcsv($fh, array_map($safe, $r), ';', '"', '');
    }
    fclose($fh);
    exit;
}

$layout['pagetitle'] = trans('Błędy IPTV');
$SMARTY->assign('iptv', $view);
$SMARTY->display('iptverrors.html');
