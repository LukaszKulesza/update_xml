<?php
declare(strict_types=1);

/**
 * Pełny skrypt: 
 * 1. Pobiera plik z https://nwchmura.pl/b2b/pl
 * 2. Zapisuje jako downloaded.xml
 * 3. Tworzy czystą kopię jako updated.xml
 * 4. Parsuje XML (struktura <PRODUCT><INDEX>SKU</INDEX><AVAILABILITY>stan</AVAILABILITY><PRICE_BRUTTO>cena</PRICE_BRUTTO>)
 * 5. Oblicza nową cenę = BRUTTO × mnożnik
 * 6. Aktualizuje stany i ceny w BaseLinker przez API
 * 7. Kończy oferty z zerowym stanem na Allegro
 */

const DOWNLOAD_URL      = 'https://nwchmura.pl/b2b/pl';
const SAVE_ORIGINAL     = 'C:\\Users\\gosc\\baselinker-sync\\novweld\\downloaded.xml';
const SAVE_UPDATED      = 'C:\\Users\\gosc\\baselinker-sync\\novweld\\updated.xml';

const BASELINKER_TOKEN   = '2003148-2002663-6MBGK4HH7LGROXCJCL42FOD1T1VSCWT4VFATIZ9RUYUGUUO5OI1RT5M1A35UHHOM';
const INVENTORY_ID      = 7443;       // Novweld
const WAREHOUSE_ID      = '8937';     // magazyn Novweld
const PRICE_GROUP_ID    = '2906';     // standard (PLN)
const ALLEGRO_ACCOUNT_ID = 2422;      // Twoje konto Allegro

const LOG_DIR = 'C:\\Users\\gosc\\baselinker-sync\\logs';
@mkdir(LOG_DIR, 0777, true);

function logLine(string $msg): void {
    $file = LOG_DIR . '\\novweld_update.log';
    file_put_contents($file, date('Y-m-d H:i:s') . " | $msg\n", FILE_APPEND);
}

// 1. Pobieranie pliku
function downloadFile(): void {
    echo "1) Pobieram plik...\n";
    $cmd = 'curl --insecure --ssl-no-revoke -L --fail --silent --show-error --output ' . escapeshellarg(SAVE_ORIGINAL) . ' ' . escapeshellarg(DOWNLOAD_URL);
    shell_exec($cmd);

    if (!is_file(SAVE_ORIGINAL) || filesize(SAVE_ORIGINAL) < 1000) {
        throw new RuntimeException("Nie udało się pobrać pliku lub jest pusty");
    }

    echo "Pobrano: " . SAVE_ORIGINAL . " (" . round(filesize(SAVE_ORIGINAL)/1024/1024, 2) . " MB)\n";
}

// 2. Tworzenie czystej kopii (updated.xml)
function createUpdatedCopy(): void {
    $content = file_get_contents(SAVE_ORIGINAL);
    if ($content === false) {
        throw new RuntimeException("Nie mogę odczytać pobranego pliku");
    }

    $success = file_put_contents(SAVE_UPDATED, $content);
    if ($success === false) {
        throw new RuntimeException("Nie mogę zapisać updated.xml");
    }

    echo "Utworzono czystą kopię: " . SAVE_UPDATED . " (" . round(filesize(SAVE_UPDATED)/1024/1024, 2) . " MB)\n";
}

// 3. Parsowanie XML – poprawiona funkcja pod Twoją strukturę
function parseProducts(string $filePath): array {
    echo "Parsuję plik: $filePath\n";

    $xml = file_get_contents($filePath);
    $xmlObj = simplexml_load_string($xml);

    if (!$xmlObj || !isset($xmlObj->PRODUCT)) {
        echo "Błąd parsowania lub brak <PRODUCT>\n";
        echo "Pierwsze 500 znaków pliku:\n" . substr($xml, 0, 500) . "\n\n";
        return [];
    }

    $map = [];
    $count = 0;

    foreach ($xmlObj->PRODUCT as $prod) {
        $sku = trim((string)($prod->INDEX ?? ''));
        if ($sku === '') continue;

        $qty   = (int)($prod->AVAILABILITY ?? 0);
        $gross = (float)str_replace(',', '.', (string)($prod->PRICE_BRUTTO ?? '0.00'));

        $map[$sku] = ['qty' => $qty, 'gross' => $gross];

        $count++;

        // Pokazujemy pierwsze 5 rekordów dla podglądu
        if ($count <= 5) {
            echo "Rekord $count: SKU = $sku | stan = $qty | brutto = $gross\n";
        }
    }

    return $map;
}

// 4. Mnożnik cen
function mult(float $gross): float {
    if ($gross < 10.0)  return 1.5;
    if ($gross < 100.0) return 1.4;
    if ($gross < 1000.0) return 1.35;
    return 1.2;
}

// 5. Wywołanie API BaseLinker (poprawione – parameters jako string)
function callApi(string $method, array $params): array {
    $jsonParams = json_encode($params);

    logLine("Wywołanie API: $method | params: " . $jsonParams);

    $ch = curl_init('https://api.baselinker.com/connector.php');
    curl_setopt_array($ch, [
        CURLOPT_POST       => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'token'      => BASELINKER_TOKEN,
            'method'     => $method,
            'parameters' => $jsonParams
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_VERBOSE        => true,
        CURLOPT_HEADER         => true,
    ]);

    $raw = curl_exec($ch);
    $info = curl_getinfo($ch);
    $error = curl_error($ch);
    curl_close($ch);

    logLine("Odpowiedź HTTP: " . $info['http_code'] . " | błąd curl: " . $error);

    $data = json_decode($raw, true) ?: [];
    if (!is_array($data)) {
        logLine("Odpowiedź nie jest JSON-em: " . $raw);
        return ['status' => 'error', 'raw' => $raw];
    }

    return $data;
}

// 6. Aktualizacja w BaseLinker
function updateBaseLinker(array $products): void {
    $updated = $ended = 0;

    foreach ($products as $sku => $data) {
        $qty   = $data['qty'];
        $gross = $data['gross'];
        $price = round($gross * mult($gross), 2);

        // Aktualizacja stanu w magazynie
        $stockPayload = [
            'inventory_id' => INVENTORY_ID,
            'products'     => [
                $sku => [
                    'stock' => [WAREHOUSE_ID => $qty]
                ]
            ]
        ];
        callApi('updateInventoryProductsStock', $stockPayload);

        // Aktualizacja ceny
        $pricePayload = [
            'inventory_id' => INVENTORY_ID,
            'products'     => [
                $sku => [
                    'prices' => [PRICE_GROUP_ID => $price]
                ]
            ]
        ];
        callApi('updateInventoryProductsPrices', $pricePayload);

        // Kończenie oferty jeśli stan = 0
        if ($qty === 0) {
            $endPayload = [
                'account_id'   => ALLEGRO_ACCOUNT_ID,
                'product_sku'  => $sku,
                'reason'       => 'Brak towaru'
            ];
            callApi('endAllegroAuctions', $endPayload);
            $ended++;
        }

        $updated++;
        echo "Zaktualizowano $sku → stan: $qty, cena: $price\n";
    }

    echo "\n=== PODSUMOWANIE ===\n";
    echo "Zaktualizowano pozycji: $updated\n";
    echo "Zakończono ofert: $ended\n";
}

// === URUCHOMIENIE ===
try {
    echo "=== START ===\n\n";
    downloadFile();
    createUpdatedCopy();

    echo "\n=== Parsowanie oryginalnego pliku ===\n";
    $original = parseProducts(SAVE_ORIGINAL);
    echo "Rekordów w downloaded.xml: " . count($original) . "\n";

    echo "\n=== Parsowanie przepisanej wersji ===\n";
    $updated = parseProducts(SAVE_UPDATED);
    echo "Rekordów w updated.xml: " . count($updated) . "\n";

    if (count($updated) > 0) {
        echo "\n=== Aktualizacja BaseLinker ===\n";
        updateBaseLinker($updated);
    } else {
        echo "\nBrak produktów do aktualizacji – sprawdź plik downloaded.xml\n";
    }

    echo "\n=== KONIEC ===\n";

} catch (Throwable $e) {
    echo "BŁĄD: " . $e->getMessage() . "\n";
    logLine("CRITICAL: " . $e->getMessage());
    exit(1);
}