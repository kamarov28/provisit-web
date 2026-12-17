<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerPic;
use App\Models\Product;
use App\Services\GoogleSheetsSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Throwable;

class MasterDataController extends Controller
{
    public function storeCustomer(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'customer_code' => 'nullable|string|max:50|unique:customers,customer_code',
            'sales_initial' => 'required|string|max:20',
            'sector' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:50',
            'is_demo' => 'nullable|boolean',
        ]);

        $code = trim((string) ($validated['customer_code'] ?? ''));
        if ($code === '') {
            $lastCode = Customer::where('customer_code', 'like', 'CUST-%')->orderByDesc('customer_code')->value('customer_code');
            $nextNum = $lastCode ? ((int) substr($lastCode, 5)) + 1 : 1;
            $code = 'CUST-'.str_pad((string) $nextNum, 5, '0', STR_PAD_LEFT);
            while (Customer::where('customer_code', $code)->exists()) {
                $nextNum++;
                $code = 'CUST-'.str_pad((string) $nextNum, 5, '0', STR_PAD_LEFT);
            }
        }

        $customer = Customer::create([
            'customer_code' => strtoupper($code),
            'name' => trim($validated['name']),
            'sales_initial' => strtoupper(trim($validated['sales_initial'])),
            'sector' => $validated['sector'] ?? null,
            'city' => $validated['city'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'is_active' => true,
            'is_demo' => (bool) ($validated['is_demo'] ?? false),
            'demo_status' => ! empty($validated['is_demo']) ? 'Available' : null,
        ]);

        $this->clearMasterCache();

        return redirect()
            ->route('visits.index')
            ->with('success', "Customer {$customer->name} berhasil ditambahkan.");
    }

    public function storeCustomerPic(Request $request)
    {
        $validated = $request->validate([
            'customer_id' => 'required|integer|exists:customers,id',
            'name' => 'required|string|max:255',
            'position' => 'nullable|string|max:150',
            'department' => 'nullable|string|max:150',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:150',
        ]);

        $pic = CustomerPic::create([
            'customer_id' => $validated['customer_id'],
            'name' => trim($validated['name']),
            'position' => $validated['position'] ?? null,
            'department' => $validated['department'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'is_primary' => false,
        ]);

        $this->clearMasterCache();

        return redirect()
            ->route('visits.index')
            ->with('success', "PIC {$pic->name} berhasil ditambahkan.");
    }

    public function storeProduct(Request $request)
    {
        $validated = $request->validate([
            'principal_id' => [
                'required',
                'integer',
                Rule::exists('principals', 'id')->where('is_active', true),
            ],
            'catalogue' => 'required|string|max:100',
            'description' => 'required|string|max:255',
            'category' => 'nullable|string|max:100',
            'unit' => 'nullable|string|max:50',
            'is_demo' => 'nullable|boolean',
        ]);

        $product = Product::create([
            'principal_id' => $validated['principal_id'],
            'catalogue' => strtoupper(trim($validated['catalogue'])),
            'name' => trim($validated['description']),
            'description' => trim($validated['description']),
            'category' => $validated['category'] ?? null,
            'unit' => $validated['unit'] ?? null,
            'is_active' => true,
            'is_demo' => (bool) ($validated['is_demo'] ?? false),
            'demo_status' => ! empty($validated['is_demo']) ? 'Available' : null,
        ]);

        $this->clearMasterCache();

        return redirect()
            ->route('visits.index')
            ->with('success', "Produk {$product->catalogue} berhasil ditambahkan.");
    }

    public function syncSheets(Request $request, GoogleSheetsSyncService $syncService)
    {
        $lock = Cache::lock('provisit_google_sheets_sync_lock', 180);

        if (!$lock->get()) {
            return back()->withErrors([
                'sync' => 'Proses sinkronisasi Google Sheets sedang berjalan. Silakan tunggu beberapa detik.',
            ]);
        }

        try {
            $actor = $request->user()?->initial ?: ($request->user()?->name ?: 'manual');
            $summary = $syncService->syncAll("manual:{$actor}");

            $msg = "Sync Google Sheets selesai ({$summary['duration_seconds']} dtk): "
                . "{$summary['products_synced']} produk, "
                . "{$summary['customers_synced']} customer, "
                . "{$summary['pics_synced']} PIC.";

            $this->clearMasterCache();

        return redirect()
                ->route('visits.index')
                ->with('success', $msg);
        } catch (Throwable $e) {
            report($e);
            return back()->withErrors([
                'sync' => 'Gagal sinkronisasi Google Sheets: ' . $e->getMessage(),
            ]);
        } finally {
            $lock->release();
        }
    }

    private function clearMasterCache(): void
    {
        Cache::forget('provisit:master:customers');
        Cache::forget('provisit:master:principals');
        Cache::forget('provisit:master:sales_users');
        Cache::forget('provisit:master:support_users');
    }
}