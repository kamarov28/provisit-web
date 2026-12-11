<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerPic;
use App\Models\Principal;
use App\Models\Product;
use Carbon\Carbon;
use Google\Client;
use Google\Service\Sheets;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class GoogleSheetsSyncService
{
    public const LAST_SYNC_CACHE_KEY = 'provisit_sheets_last_sync';

    private function makeSheetsClient(): Sheets
    {
        $credRelPath = (string) config('services.google_sheets.credentials', 'storage/app/google/service-account.json');
        $credFullPath = str_starts_with($credRelPath, '/') || preg_match('/^[A-Za-z]:\\\\/', $credRelPath)
            ? $credRelPath
            : base_path($credRelPath);

        if (!is_file($credFullPath)) {
            throw new RuntimeException("File kredensial Google Service Account tidak ditemukan di: {$credRelPath}");
        }

        $client = new Client();
        $client->setApplicationName('PROvisit Sheets Sync');
        $client->setAuthConfig($credFullPath);
        $client->addScope(Sheets::SPREADSHEETS_READONLY);

        return new Sheets($client);
    }

    public function syncAll(string $triggeredBy = 'scheduler'): array
    {
        $startedAt = now('Asia/Jakarta');
        $sheets = $this->makeSheetsClient();

        $productStats = $this->syncProducts($sheets);
        $demoStats = $this->syncDemoProducts($sheets);
        $customerStats = $this->syncCustomersAndPics($sheets);

        $summary = [
            'synced_at' => now('Asia/Jakarta')->toIso8601String(),
            'synced_at_formatted' => now('Asia/Jakarta')->format('d M Y, H:i') . ' WIB',
            'triggered_by' => $triggeredBy,
            'duration_seconds' => round($startedAt->diffInMilliseconds(now('Asia/Jakarta')) / 1000, 2),
            'products_synced' => $productStats['products'],
            'demo_products_synced' => $demoStats['products'],
            'principals_synced' => $productStats['principals'],
            'customers_synced' => $customerStats['customers'],
            'pics_synced' => $customerStats['pics'],
        ];

        Cache::forever(self::LAST_SYNC_CACHE_KEY, $summary);

        return $summary;
    }

    private function syncProducts(Sheets $sheets): array
    {
        $masterId = (string) config('services.google_sheets.product_master_id');
        $pricelistId = (string) config('services.google_sheets.pricelist_id');

        if ($pricelistId === '' || $pricelistId === 'ISI_ID_SPREADSHEET_PRICELIST_2026_DI_SINI') {
            throw new RuntimeException('SHEET_PRICELIST_ID belum diisi di file .env.');
        }

        $masterMeta = [];
        if ($masterId !== '') {
            $masterRows = $this->fetchRange($sheets, $masterId, 'Product_Details!A1:Z');
            if (count($masterRows) >= 2) {
                $mHeaders = $this->mapHeaders($masterRows[0]);
                $catIdx = $mHeaders['CATALOGUE'] ?? null;
                $categoryIdx = $mHeaders['PRODUCT CATEGORY'] ?? null;
                $funcIdx = $mHeaders['FUNCTION'] ?? null;

                if ($catIdx !== null) {
                    for ($i = 1; $i < count($masterRows); $i++) {
                        $row = $masterRows[$i];
                        $cat = $this->normalizeCatalogue($row[$catIdx] ?? '');
                        if ($cat === '') {
                            continue;
                        }
                        $masterMeta[$cat] = [
                            'category' => $categoryIdx !== null ? trim((string) ($row[$categoryIdx] ?? '')) : '',
                            'function' => $funcIdx !== null ? trim((string) ($row[$funcIdx] ?? '')) : '',
                        ];
                    }
                }
            }
        }

        $plRows = $this->fetchRange($sheets, $pricelistId, 'PL_2026_DB!A1:Z');
        if (count($plRows) < 2) {
            Cache::forget('provisit:master:customers'); Cache::forget('provisit:master:principals'); Cache::forget('provisit:master:sales_users'); Cache::forget('provisit:master:support_users');

        return ['products' => 0, 'principals' => 0];
        }

        $headers = $this->mapHeaders($plRows[0]);
        $idxCat = $headers['CATALOGUE'] ?? null;
        $idxDesc = $headers['DESCRIPTION'] ?? null;
        $idxKemasan = $headers['KEMASAN'] ?? null;
        $idxPrincipal = $headers['PRINCIPAL'] ?? null;
        $idxPG = $headers['PRINCIPAL GROUPING'] ?? null;
        $idxStatus = $headers['PRODUCT_STATUS'] ?? ($headers['PRODUCT STATUS'] ?? null);
        $idxHarga = $headers['HARGA_PL'] ?? null;
        $idxCategory = $headers['PRODUCT CATEGORY'] ?? null;
        $idxFunc = $headers['FUNCTION'] ?? null;

        if ($idxCat === null || $idxDesc === null) {
            throw new RuntimeException('Header CATALOGUE atau DESCRIPTION tidak ditemukan di sheet PL_2026_DB.');
        }

        $principalMap = Principal::all(['id', 'name'])->mapWithKeys(fn ($p) => [mb_strtolower(trim($p->name)) => $p->id])->all();
        $now = now();
        $upsertRows = [];

        for ($i = 1; $i < count($plRows); $i++) {
            $row = $plRows[$i];
            $catalogue = $this->normalizeCatalogue($row[$idxCat] ?? '');
            if ($catalogue === '') {
                continue;
            }

            $description = trim((string) ($row[$idxDesc] ?? ''));
            if ($description === '') {
                $description = $catalogue;
            }

            $kemasan = $idxKemasan !== null ? trim((string) ($row[$idxKemasan] ?? '')) : null;
            $rawPrincipal = $idxPrincipal !== null
    ? trim((string) ($row[$idxPrincipal] ?? ''))
    : '';

$pg = $idxPG !== null
    ? trim((string) ($row[$idxPG] ?? ''))
    : null;

$principalName = $pg ?: $rawPrincipal;
            $statusRaw = $idxStatus !== null ? trim((string) ($row[$idxStatus] ?? '')) : '';
            $harga = $idxHarga !== null ? $this->parseHarga($row[$idxHarga] ?? null) : null;

            $category = ($idxCategory !== null ? trim((string) ($row[$idxCategory] ?? '')) : '')
                ?: ($masterMeta[$catalogue]['category'] ?? null);
            $func = ($idxFunc !== null ? trim((string) ($row[$idxFunc] ?? '')) : '')
                ?: ($masterMeta[$catalogue]['function'] ?? null);

            $principalId = null;
            if ($principalName !== '') {
                if (!isset($principalMap[$principalName])) {
                    $p = Principal::firstOrCreate(
                        ['name' => $principalName],
                        ['is_active' => true]
                    );
                    $principalMap[$principalName] = $p->id;
                }
                $principalId = $principalMap[$principalName];
            }

            $statusLower = strtolower($statusRaw);
            $isActive = !str_contains($statusLower, 'not')
                && !str_contains($statusLower, 'discontinue')
                && !str_contains($statusLower, 'inactive');

            $upsertRows[$catalogue] = [
                'catalogue' => $catalogue,
                'principal_id' => $principalId,
                'principal_grouping' => $pg ?: null,
                'name' => mb_substr($description, 0, 255),
                'description' => $description,
                'category' => $category ?: null,
                'product_function' => $func ?: null,
                'unit' => $kemasan ?: null,
                'harga_pl' => $harga,
                'is_active' => $isActive,
                'is_demo' => false,
                'updated_at' => $now,
                'created_at' => $now,
            ];
        }

        $items = array_values($upsertRows);
        foreach (array_chunk($items, 500) as $chunk) {
            Product::upsert(
                $chunk,
                ['catalogue', 'is_demo'],
                [
                    'principal_id',
                    'principal_grouping',
                    'name',
                    'description',
                    'category',
                    'product_function',
                    'unit',
                    'harga_pl',
                    'is_active',
                    'updated_at',
                ]
            );
        }

        Cache::forget('provisit:master:customers'); Cache::forget('provisit:master:principals'); Cache::forget('provisit:master:sales_users'); Cache::forget('provisit:master:support_users');

        return [
            'products' => count($items),
            'principals' => count($principalMap),
        ];
    }

    private function syncDemoProducts(Sheets $sheets): array
    {
        $demoSheetId = (string) config('services.google_sheets.demo_product_id');
        if ($demoSheetId === '' || $demoSheetId === 'ISI_ID_SPREADSHEET_DEMO_PRODUCT_DI_SINI') {
            return ['products' => 0];
        }

        $range = (string) config('services.google_sheets.demo_product_range', 'Demo_Product_DB!A1:Z');
        $rows = $this->fetchRange($sheets, $demoSheetId, $range);
        if (count($rows) < 2) {
            return ['products' => 0];
        }

        $headers = $this->mapHeaders($rows[0]);
        $idxCat = $headers['CATALOGUE NUMBER'] ?? ($headers['CATALOGUE'] ?? ($headers['KODE KATALOG'] ?? null));
        $idxDesc = $headers['NAMA BARANG'] ?? ($headers['DESCRIPTION'] ?? ($headers['NAMA PRODUK'] ?? ($headers['PRODUCT NAME'] ?? null)));
        $idxKemasan = $headers['KEMASAN'] ?? ($headers['UNIT'] ?? null);
        $idxPrincipal = $headers['PRINCIPAL'] ?? null;
        $idxPG = $headers['PRINCIPAL GROUPING'] ?? null;
        $idxCategory = $headers['KATEGORI'] ?? ($headers['PRODUCT CATEGORY'] ?? ($headers['CATEGORY'] ?? null));
        $idxFunc = $headers['FUNCTION'] ?? null;
        $idxStatus = $headers['STATUS'] ?? ($headers['DEMO_STATUS'] ?? ($headers['PRODUCT_STATUS'] ?? null));

        if ($idxCat === null || $idxDesc === null) {
            throw new RuntimeException('Header CATALOGUE atau DESCRIPTION tidak ditemukan di sheet Produk Demo.');
        }

        $principalMap = Principal::all(['id', 'name'])->mapWithKeys(fn ($p) => [mb_strtolower(trim($p->name)) => $p->id])->all();
        $now = now();
        $upsertRows = [];

        for ($i = 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            $catalogue = $this->normalizeCatalogue($row[$idxCat] ?? '');
            if ($catalogue === '') {
                continue;
            }

            $description = trim((string) ($row[$idxDesc] ?? '')) ?: $catalogue;
            $kemasan = $idxKemasan !== null ? trim((string) ($row[$idxKemasan] ?? '')) : null;
            $rawPrincipal = $idxPrincipal !== null
    ? trim((string) ($row[$idxPrincipal] ?? ''))
    : '';

$pg = $idxPG !== null
    ? trim((string) ($row[$idxPG] ?? ''))
    : null;

$principalName = $pg ?: $rawPrincipal;
            $category = $idxCategory !== null ? trim((string) ($row[$idxCategory] ?? '')) : null;
            $func = $idxFunc !== null ? trim((string) ($row[$idxFunc] ?? '')) : null;
            $statusRaw = $idxStatus !== null ? trim((string) ($row[$idxStatus] ?? '')) : '';

            $principalId = null;
            if ($principalName !== '') {
                if (! isset($principalMap[$principalName])) {
                    $p = Principal::firstOrCreate(['name' => $principalName], ['is_active' => true]);
                    $principalMap[$principalName] = $p->id;
                }
                $principalId = $principalMap[$principalName];
            }

            $statusLower = strtolower($statusRaw);
            $isActive = ! str_contains($statusLower, 'not')
                && ! str_contains($statusLower, 'discontinue')
                && ! str_contains($statusLower, 'inactive');

            $upsertRows[$catalogue] = [
                'catalogue' => $catalogue,
                'principal_id' => $principalId,
                'principal_grouping' => $pg ?: null,
                'name' => mb_substr($description, 0, 255),
                'description' => $description,
                'category' => $category ?: null,
                'product_function' => $func ?: null,
                'unit' => $kemasan ?: null,
                'harga_pl' => null,
                'is_active' => $isActive,
                'is_demo' => true,
                'demo_status' => $statusRaw !== '' ? mb_substr($statusRaw, 0, 50) : 'Available',
                'updated_at' => $now,
                'created_at' => $now,
            ];
        }

        $items = array_values($upsertRows);
        foreach (array_chunk($items, 500) as $chunk) {
            Product::upsert(
                $chunk,
                ['catalogue', 'is_demo'],
                [
                    'principal_id',
                    'principal_grouping',
                    'name',
                    'description',
                    'category',
                    'product_function',
                    'unit',
                    'is_active',
                    'demo_status',
                    'updated_at',
                ]
            );
        }

        return ['products' => count($items)];
    }

    private function syncCustomersAndPics(Sheets $sheets): array
    {
        $customerSheetId = (string) config('services.google_sheets.customer_id');
        if ($customerSheetId === '' || $customerSheetId === 'ISI_ID_SPREADSHEET_CUSTOMER_DI_SINI') {
            throw new RuntimeException('SHEET_CUSTOMER_ID belum diisi di file .env.');
        }

        $companyRows = $this->fetchRange($sheets, $customerSheetId, 'Customer_by_Company_MAIN!A2:L');
        $now = now();
        $customerUpserts = [];

        foreach ($companyRows as $row) {
            $customerCode = strtoupper(trim((string) ($row[0] ?? '')));
            $displayCode = $customerCode;
            $name = trim((string) ($row[2] ?? ''));

            if ($customerCode === '' || $name === '') {
                continue;
            }

            $npwpName = trim((string) ($row[3] ?? ''));
            $type = trim((string) ($row[4] ?? ''));
            $picSales = strtoupper(trim((string) ($row[5] ?? '')));
            $picGroup = trim((string) ($row[6] ?? ''));
            $top = trim((string) ($row[7] ?? ''));
            $npwp = trim((string) ($row[8] ?? ''));
            $accountStatus = trim((string) ($row[9] ?? ''));
            $leadSince = $this->parseDate($row[10] ?? null);

            $statusLower = strtolower($accountStatus);
            $isActive = !in_array($statusLower, ['inactive', 'blacklist', 'closed'], true);

            $customerUpserts[$customerCode] = [
                'customer_code' => $customerCode,
                'customer_id_real' => $displayCode ?: $customerCode,
                'name' => mb_substr($name, 0, 255),
                'npwp_name' => $npwpName !== '' ? mb_substr($npwpName, 0, 255) : null,
                'sector' => $type !== '' ? mb_substr($type, 0, 100) : null,
                'sales_initial' => $picSales !== '' ? mb_substr($picSales, 0, 10) : null,
                'pic_group' => $picGroup !== '' ? mb_substr($picGroup, 0, 50) : null,
                'top' => $top !== '' ? mb_substr($top, 0, 50) : null,
                'npwp' => $npwp !== '' ? mb_substr($npwp, 0, 50) : null,
                'account_status' => $accountStatus !== '' ? mb_substr($accountStatus, 0, 50) : null,
                'lead_since' => $leadSince,
                'is_active' => $isActive,
                'updated_at' => $now,
                'created_at' => $now,
            ];
        }

        $companyItems = array_values($customerUpserts);
        foreach (array_chunk($companyItems, 500) as $chunk) {
            Customer::upsert(
                $chunk,
                ['customer_code'],
                [
                    'customer_id_real',
                    'name',
                    'npwp_name',
                    'sector',
                    'sales_initial',
                    'pic_group',
                    'top',
                    'npwp',
                    'account_status',
                    'lead_since',
                    'is_active',
                    'updated_at',
                ]
            );
        }

        $validCodes = array_keys($customerUpserts);
        if (!empty($validCodes)) {
            Customer::whereNotIn('customer_code', $validCodes)
                ->whereNotIn('id', DB::table('visits')->whereNotNull('customer_id')->select('customer_id'))
                ->delete();
        }

        $customerIdByCode = Customer::whereNotNull('customer_code')
            ->pluck('id', 'customer_code')
            ->mapWithKeys(fn ($id, $code) => [strtoupper(trim((string) $code)) => $id])
            ->all();

        $picRows = $this->fetchRange($sheets, $customerSheetId, 'Customer_by_PIC_MAIN!A2:L');

        $existingPics = CustomerPic::select('id', 'customer_id', 'name', 'is_primary')->get();
        $picLookup = [];
        $hasPrimaryByCustomer = [];

        foreach ($existingPics as $ep) {
            $key = $ep->customer_id . '|' . mb_strtolower(trim($ep->name));
            $picLookup[$key] = $ep->id;
            if ($ep->is_primary) {
                $hasPrimaryByCustomer[$ep->customer_id] = true;
            }
        }

        $picsSynced = 0;

        DB::transaction(function () use ($picRows, $customerIdByCode, &$picLookup, &$hasPrimaryByCustomer, &$picsSynced) {
            foreach ($picRows as $row) {
                $custCode = strtoupper(trim((string) ($row[0] ?? '')));
                $picName = trim((string) ($row[3] ?? ''));

                if ($custCode === '' || $picName === '') {
                    continue;
                }

                $customerId = $customerIdByCode[$custCode] ?? null;
                if (!$customerId) {
                    continue;
                }

                $position = trim((string) ($row[4] ?? ''));
                $locationType = trim((string) ($row[5] ?? ''));
                $phone = trim((string) ($row[6] ?? ''));
                $email = trim((string) ($row[7] ?? ''));
                $status = trim((string) ($row[8] ?? ''));
                $address = trim((string) ($row[9] ?? ''));
                $gender = trim((string) ($row[10] ?? ''));
                $deliveryCluster = trim((string) ($row[11] ?? ''));

                $lookupKey = $customerId . '|' . mb_strtolower($picName);
                $existingId = $picLookup[$lookupKey] ?? null;

                $payload = [
                    'customer_id' => $customerId,
                    'name' => mb_substr($picName, 0, 255),
                    'position' => $position !== '' ? mb_substr($position, 0, 100) : null,
                    'department' => $locationType !== '' ? mb_substr($locationType, 0, 100) : null,
                    'phone' => $phone !== '' ? mb_substr($phone, 0, 255) : null,
                    'email' => $email !== '' ? mb_substr($email, 0, 255) : null,
                    'status' => $status !== '' ? mb_substr($status, 0, 50) : null,
                    'address' => $address !== '' ? $address : null,
                    'gender' => $gender !== '' ? mb_substr($gender, 0, 30) : null,
                    'delivery_cluster' => $deliveryCluster !== '' ? mb_substr($deliveryCluster, 0, 100) : null,
                ];

                if ($existingId) {
                    CustomerPic::where('id', $existingId)->update($payload);
                } else {
                    $isPrimary = empty($hasPrimaryByCustomer[$customerId]);
                    $created = CustomerPic::create(array_merge($payload, [
                        'is_primary' => $isPrimary,
                    ]));
                    $picLookup[$lookupKey] = $created->id;
                    if ($isPrimary) {
                        $hasPrimaryByCustomer[$customerId] = true;
                    }
                }

                $picsSynced++;
            }
        });

        Cache::forget('provisit:master:customers'); Cache::forget('provisit:master:principals'); Cache::forget('provisit:master:sales_users'); Cache::forget('provisit:master:support_users');

        return [
            'customers' => count($companyItems),
            'pics' => $picsSynced,
        ];
    }

    private function fetchRange(Sheets $sheets, string $spreadsheetId, string $range): array
    {
        $response = $sheets->spreadsheets_values->get($spreadsheetId, $range, [
            'valueRenderOption' => 'FORMATTED_VALUE',
        ]);

        return $response->getValues() ?? [];
    }

    private function mapHeaders(array $headerRow): array
    {
        $map = [];
        foreach ($headerRow as $idx => $h) {
            $clean = strtoupper(trim(str_replace("\u{00A0}", ' ', (string) $h)));
            if ($clean !== '') {
                $map[$clean] = $idx;
            }
        }
        return $map;
    }

    private function normalizeCatalogue(mixed $value): string
    {
        $str = str_replace("\u{00A0}", ' ', (string) ($value ?? ''));
        return preg_replace('/\s+/u', ' ', trim($str)) ?? '';
    }

    private function parseHarga(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }

        $s = trim(str_replace(['Rp', 'rp', 'IDR', "\u{00A0}", ' '], '', (string) $value));
        if ($s === '' || $s === '-') {
            return null;
        }

        $s = preg_replace('/[.,](?=\d{3}\b)/', '', $s);
        $s = str_replace(',', '.', $s);

        return is_numeric($s) ? round((float) $s, 2) : null;
    }

    private function parseDate(mixed $value): ?string
    {
        $s = trim((string) ($value ?? ''));
        if ($s === '') {
            return null;
        }

        try {
            if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $s)) {
                return Carbon::createFromFormat('d/m/Y', $s)->format('Y-m-d');
            }
            return Carbon::parse($s)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}

