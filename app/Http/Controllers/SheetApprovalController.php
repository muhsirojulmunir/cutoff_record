<?php

namespace App\Http\Controllers;

use App\Models\CutOffOrder;
use App\Models\SheetChangeApproval;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SheetApprovalController extends Controller
{
    private function authorizeSuperAdmin(Request $request): void
    {
        $user = $request->user();
        $isSuperAdmin = $user && (
            $user->isSuperAdmin() ||
            $user->roles->contains('name', 'Super Admin')
        );

        if (! $isSuperAdmin) {
            abort(403, 'Hanya Super Admin yang dapat mengakses Approval Spreadsheet.');
        }
    }

    public function index(Request $request): Response
    {
        $this->authorizeSuperAdmin($request);
        SheetChangeApproval::ensureTable();

        $status = (string) $request->query('status', 'pending');
        if (! in_array($status, ['pending', 'approved', 'rejected', 'all'], true)) {
            $status = 'pending';
        }
        $search = trim((string) $request->query('search', ''));

        $query = SheetChangeApproval::query()
            ->with(['reviewer:id,name', 'cutOffOrder:id,order_number,channel,product_name,sku_utama,info_gudang,sku_pengganti,jl_number'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('channel', 'like', "%{$search}%")
                    ->orWhere('edited_column', 'like', "%{$search}%");
            });
        }

        $approvals = $query->paginate(30)->withQueryString();

        $summary = [
            'pending'  => SheetChangeApproval::where('status', 'pending')->count(),
            'approved' => SheetChangeApproval::where('status', 'approved')->count(),
            'rejected' => SheetChangeApproval::where('status', 'rejected')->count(),
        ];

        return Inertia::render('SheetApproval/Index', [
            'approvals' => $approvals,
            'summary'   => $summary,
            'filters'   => [
                'status' => $status,
                'search' => $search,
            ],
        ]);
    }

    public function approve(Request $request, SheetChangeApproval $sheetApproval): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        SheetChangeApproval::ensureTable();

        if ($sheetApproval->status !== 'pending') {
            return back()->with('error', 'Data approval ini sudah diproses sebelumnya.');
        }

        $note = trim((string) $request->input('review_note', ''));
        $this->applyApproval($sheetApproval, (int) $request->user()->id, $note !== '' ? $note : null);
        CutOffOrder::bumpCacheVersion();

        return back()->with('success', "Perubahan untuk #{$sheetApproval->order_number} disetujui & masuk ke Pesanan Cut Off.");
    }

    public function approveBulk(Request $request): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        SheetChangeApproval::ensureTable();

        $validated = $request->validate([
            'ids'   => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $items = SheetChangeApproval::query()
            ->whereIn('id', $validated['ids'])
            ->where('status', 'pending')
            ->get();

        if ($items->isEmpty()) {
            return back()->with('error', 'Tidak ada item pending yang dipilih.');
        }

        $reviewerId = (int) $request->user()->id;
        foreach ($items as $item) {
            $this->applyApproval($item, $reviewerId, 'Approve massal');
        }
        CutOffOrder::bumpCacheVersion();

        return back()->with('success', "Berhasil menyetujui {$items->count()} perubahan spreadsheet.");
    }

    public function reject(Request $request, SheetChangeApproval $sheetApproval): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        SheetChangeApproval::ensureTable();

        if ($sheetApproval->status !== 'pending') {
            return back()->with('error', 'Data approval ini sudah diproses sebelumnya.');
        }

        $note = trim((string) $request->input('review_note', ''));
        $sheetApproval->update([
            'status'      => 'rejected',
            'reviewed_by' => (int) $request->user()->id,
            'reviewed_at' => now(),
            'review_note' => $note !== '' ? $note : null,
        ]);

        return back()->with('success', "Perubahan #{$sheetApproval->order_number} ditolak. Data Pesanan Cut Off tetap aman.");
    }

    private function applyApproval(SheetChangeApproval $approval, int $reviewerId, ?string $note): void
    {
        DB::transaction(function () use ($approval, $reviewerId, $note) {
            $payload = is_array($approval->payload) ? $approval->payload : [];
            $orderNumber = trim((string) $approval->order_number);

            $existing = $approval->cut_off_order_id
                ? CutOffOrder::find($approval->cut_off_order_id)
                : CutOffOrder::query()->whereRaw('UPPER(TRIM(order_number)) = ?', [strtoupper($orderNumber)])->first();

            if ($existing) {
                $allowedFields = [
                    'channel', 'jl_number', 'buyer_username', 'shipping_courier',
                    'sku_utama', 'sku_pengganti', 'product_name', 'variation_name',
                    'qty', 'recheck_qty', 'package_count', 'info_gudang',
                    'order_status', 'keterangan_solutif', 'est_net_income',
                    'marketplace_net_payout', 'sheet_dpp', 'dpp_number',
                ];
                $updates = [];
                foreach ($allowedFields as $field) {
                    if (array_key_exists($field, $payload)) {
                        $updates[$field] = $payload[$field];
                    }
                }
                if (! empty($updates)) {
                    $existing->update($updates);
                }
            } else {
                $todayWib = now('Asia/Jakarta')->toDateString();
                $orderDate = ! empty($payload['order_date'])
                    ? (string) $payload['order_date']
                    : ($approval->order_date?->format('Y-m-d') ?? $todayWib);

                $processedAt = $orderDate === $todayWib
                    ? now('Asia/Jakarta')->format('Y-m-d H:i:s')
                    : $orderDate . ' 00:00:00';

                $created = CutOffOrder::create([
                    'order_number'           => $orderNumber,
                    'order_date'             => $orderDate,
                    'processed_at'           => $processedAt,
                    'channel'                => ! empty($payload['channel']) ? (string) $payload['channel'] : ($approval->channel ?: 'MANUAL'),
                    'jl_number'              => $payload['jl_number'] ?? null,
                    'buyer_username'         => $payload['buyer_username'] ?? null,
                    'shipping_courier'       => $payload['shipping_courier'] ?? null,
                    'sku_utama'              => $payload['sku_utama'] ?? null,
                    'sku_pengganti'          => $payload['sku_pengganti'] ?? null,
                    'product_name'           => $payload['product_name'] ?? null,
                    'variation_name'         => $payload['variation_name'] ?? null,
                    'qty'                    => (int) ($payload['qty'] ?? 1),
                    'recheck_qty'            => $payload['recheck_qty'] ?? null,
                    'package_count'          => $payload['package_count'] ?? null,
                    'info_gudang'            => $payload['info_gudang'] ?? null,
                    'order_status'           => $payload['order_status'] ?? 'Diproses',
                    'keterangan_solutif'     => $payload['keterangan_solutif'] ?? null,
                    'est_net_income'         => (float) ($payload['est_net_income'] ?? 0),
                    'marketplace_net_payout' => (float) ($payload['marketplace_net_payout'] ?? 0),
                    'sheet_dpp'              => $payload['sheet_dpp'] ?? null,
                    'dpp_number'             => $payload['dpp_number'] ?? null,
                ]);
                $approval->cut_off_order_id = $created->id;
            }

            $approval->status = 'approved';
            $approval->reviewed_by = $reviewerId;
            $approval->reviewed_at = now();
            $approval->review_note = $note;
            $approval->save();
        });
    }
}
