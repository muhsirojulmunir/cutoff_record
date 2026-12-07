<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CutOffReturn extends Model
{
    use HasFactory, SoftDeletes;

    private static bool $stageSchemaChecked = false;

    public const CLOSED_STATUSES = [
        'ACCEPTED',
        'CANCELLED',
        'CLOSED',
        'REFUND_PAID',
        'COMPLETED',
        'REJECTED',
        'RETURN_OR_REFUND_REQUEST_COMPLETE',
        'RETURN_OR_REFUND_REQUEST_SUCCESS',
        'RETURN_OR_REFUND_REQUEST_CANCEL',
        'RETURN_OR_REFUND_REQUEST_CANCELLED',
        'REFUND_OR_RETURN_REQUEST_REJECT',
        'RETURN_OR_REFUND_REQUEST_REJECT',
        'RETURN_OR_REFUND_REQUEST_REJECTED',
        'REPLACEMENT_REQUEST_COMPLETE',
        'REPLACEMENT_REQUEST_CANCEL',
        'REPLACEMENT_REQUEST_CANCELLED',
        'REPLACEMENT_REQUEST_REJECT',
        'REPLACEMENT_REQUEST_REJECTED',
    ];

    public const API_DISPUTED_STATUSES = [
        'SELLER_DISPUTE',
        'DISPUTING',
        'DISPUTE_ONGOING',
        'SELLER_DISPUTED',
        'ARBITRATION_IN_PROGRESS',
        'PLATFORM_ARBITRATION',
    ];

    public const ARRIVED_LOGISTICS_STATUSES = [
        'LOGISTICS_DELIVERY_DONE',
        'DELIVERED',
        'DELIVERY_DONE',
        'ARRIVED',
    ];

    public const LOGISTICS_ISSUE_STATUSES = [
        'LOGISTICS_RETURN',
        'FAILED_DELIVERY',
    ];

    public const LOGISTICS_ISSUE_LOGISTICS_STATUSES = [
        'LOGISTICS_DELIVERY_FAILED',
        'LOGISTICS_RETURNING_TO_SELLER',
        'LOGISTICS_RETURNED_TO_SELLER',
        'LOGISTICS_LOST',
        'DELIVERY_FAILED',
        'LOST',
    ];

    public const IN_TRANSIT_LOGISTICS_STATUSES = [
        'LOGISTICS_REQUEST_CREATED',
        'LOGISTICS_PICKUP_DONE',
        'LOGISTICS_IN_TRANSIT',
        'LOGISTICS_READY',
        'WAIT_FOR_PICKUP',
        'IN_TRANSIT',
        'PICKUP_DONE',
        'SHIPPED',
        'AWAITING_BUYER_SHIP',
        'BUYER_SHIPPED_ITEM',
        'SELLER_RECEIVING',
        'REPLACEMENT_REQUEST_AWAITING_BUYER_SHIP',
        'REPLACEMENT_REQUEST_BUYER_SHIPPED_ITEM',
    ];

    public const IN_TRANSIT_RETURN_STATUSES = [
        'AWAITING_BUYER_SHIP',
        'BUYER_SHIPPED_ITEM',
        'SELLER_RECEIVING',
        'REPLACEMENT_REQUEST_AWAITING_BUYER_SHIP',
        'REPLACEMENT_REQUEST_BUYER_SHIPPED_ITEM',
    ];

    public const AWAITING_VALIDATION_STATUSES = [
        'SELLER_DISPUTE_PENDING',
        'AWAITING_SELLER_REVIEW',
        'AWAITING_SELLER_APPROVAL',
        'AWAITING_SELLER_CONFIRMATION',
        'PENDING_SELLER_CONFIRMATION',
        'PENDING_SELLER_RESPONSE',
        'AWAITING_SELLER_ACTION',
        'REJECT_RECEIVE_PACKAGE',
        'RETURN_OR_REFUND_REQUEST_PARTIAL_REFUND_PENDING',
        'REPLACEMENT_REQUEST_AWAITING_SELLER_ACTION',
        'REPLACEMENT_REQUEST_PENDING',
        'JUDGING',
    ];

    public const PLATFORM_REVIEW_STATUSES = [
        'REQUESTED',
        'RETURN_OR_REFUND_REQUEST_PENDING',
    ];

    protected $table = 'cut_off_returns';

    protected $fillable = [
        'no_urut',
        'marketplace',
        'tgl_input_mp',
        'nama_barang_mp',
        'jml_produk_mp',
        'no_invoice_mp',
        'no_invoice_baru',
        'no_retur',
        'no_rj',
        'tgl_rj',
        'tgl_terima_brg',
        'nama_barang_fisik',
        'jml_brg_fisik',
        'keterangan',
        'barcode',
        'tgl_banding',
        'no_pengajuan',
        'no_pesanan_baru',
        'due_date',
        'return_status',
        'return_logistics_status',
        'return_shipped_at',
        'estimated_arrival_at',
        'arrival_eta_source',
        'needs_action',
        'dispute_action',
        'dispute_action_at',
        'dispute_action_by',
        'dispute_action_note',
        'refund_amount',
        'seller_solution',
    ];

    protected $appends = [
        'seller_center_url',
        'workflow_stage',
    ];

    protected $casts = [
        'tgl_input_mp'         => 'date',
        'tgl_rj'               => 'date',
        'tgl_terima_brg'       => 'date',
        'due_date'             => 'datetime',
        'return_shipped_at'    => 'datetime',
        'estimated_arrival_at' => 'datetime',
        'dispute_action_at'    => 'datetime',
        'needs_action'         => 'boolean',
        'refund_amount'        => 'float',
        'no_urut'              => 'integer',
        'jml_produk_mp'        => 'integer',
        'jml_brg_fisik'        => 'integer',
    ];

    /**
     * Pastikan kolom lifecycle retur tersedia agar tetap aman jika deploy tanpa shell migrate.
     */
    public static function ensureReturnStageSchema(): void
    {
        if (self::$stageSchemaChecked) {
            return;
        }

        try {
            if (! Schema::hasTable('cut_off_returns')) {
                return;
            }

            if (! Schema::hasColumn('cut_off_returns', 'dispute_action')) {
                Schema::table('cut_off_returns', function (Blueprint $table) {
                    if (! Schema::hasColumn('cut_off_returns', 'return_logistics_status')) {
                        $table->string('return_logistics_status', 80)->nullable()->index()->after('return_status');
                    }
                    if (! Schema::hasColumn('cut_off_returns', 'return_shipped_at')) {
                        $table->timestamp('return_shipped_at')->nullable()->after('return_logistics_status');
                    }
                    if (! Schema::hasColumn('cut_off_returns', 'estimated_arrival_at')) {
                        $table->timestamp('estimated_arrival_at')->nullable()->after('return_shipped_at');
                    }
                    if (! Schema::hasColumn('cut_off_returns', 'arrival_eta_source')) {
                        $table->string('arrival_eta_source', 30)->nullable()->after('estimated_arrival_at');
                    }
                    if (! Schema::hasColumn('cut_off_returns', 'dispute_action')) {
                        $table->string('dispute_action', 40)->nullable()->index()->after('needs_action');
                    }
                    if (! Schema::hasColumn('cut_off_returns', 'dispute_action_at')) {
                        $table->timestamp('dispute_action_at')->nullable()->after('dispute_action');
                    }
                    if (! Schema::hasColumn('cut_off_returns', 'dispute_action_by')) {
                        $table->string('dispute_action_by', 120)->nullable()->after('dispute_action_at');
                    }
                    if (! Schema::hasColumn('cut_off_returns', 'dispute_action_note')) {
                        $table->string('dispute_action_note', 255)->nullable()->after('dispute_action_by');
                    }
                });
            }

            self::$stageSchemaChecked = true;
        } catch (\Throwable) {
            // Abaikan bila schema check tidak dapat dijalankan
        }
    }

    /**
     * Tentukan tahap lifecycle retur secara otomatis & deterministik.
     */
    public function getWorkflowStageAttribute(): string
    {
        $statusUpper    = strtoupper(trim((string) ($this->attributes['return_status'] ?? '')));
        $logisticsUpper = strtoupper(trim((string) ($this->attributes['return_logistics_status'] ?? '')));
        $disputeAction  = strtolower(trim((string) ($this->attributes['dispute_action'] ?? '')));
        $tglBanding     = strtolower(trim((string) ($this->attributes['tgl_banding'] ?? '')));
        $hasArrivedWarehouse = ! empty($this->attributes['tgl_terima_brg']);
        $needsAction    = (bool) ($this->attributes['needs_action'] ?? false);

        if ($disputeAction === 'no_appeal_needed' || str_contains($tglBanding, 'tidak perlu')) {
            return 'no_appeal_needed';
        }

        if (in_array($statusUpper, self::CLOSED_STATUSES, true)) {
            return 'resolved';
        }

        if (
            $disputeAction === 'appeal_submitted'
            || in_array($statusUpper, self::API_DISPUTED_STATUSES, true)
            || str_contains($tglBanding, 'sudah')
        ) {
            return 'appeal_submitted';
        }

        $isLogisticsIssue = in_array($statusUpper, self::LOGISTICS_ISSUE_STATUSES, true)
            || in_array($logisticsUpper, self::LOGISTICS_ISSUE_LOGISTICS_STATUSES, true);

        if ($isLogisticsIssue) {
            return $hasArrivedWarehouse ? 'resolved' : 'logistics_issue';
        }

        $arrivedByLogistics   = in_array($logisticsUpper, self::ARRIVED_LOGISTICS_STATUSES, true);
        $awaitingValidation   = in_array($statusUpper, self::AWAITING_VALIDATION_STATUSES, true);
        $inTransitByLogistics = in_array($logisticsUpper, self::IN_TRANSIT_LOGISTICS_STATUSES, true);
        $inTransitByStatus    = in_array($statusUpper, self::IN_TRANSIT_RETURN_STATUSES, true);
        $isPlatformReview     = in_array($statusUpper, self::PLATFORM_REVIEW_STATUSES, true);

        if (! $hasArrivedWarehouse && ! $arrivedByLogistics && ! $awaitingValidation && ($inTransitByLogistics || $inTransitByStatus)) {
            return 'otw_office';
        }

        if (! $hasArrivedWarehouse && ! $arrivedByLogistics && ! $awaitingValidation && $isPlatformReview) {
            return 'platform_review';
        }

        if (
            $arrivedByLogistics
            || $awaitingValidation
            || ($hasArrivedWarehouse && in_array($statusUpper, ['PROCESSING', 'REQUESTED'], true))
            || ($needsAction && ! $isPlatformReview)
        ) {
            return 'awaiting_appeal';
        }

        return 'resolved';
    }

    /**
     * Link langsung ke kasus retur/sengketa di Shopee atau TikTok Seller Center.
     */
    public function getSellerCenterUrlAttribute(): ?string
    {
        $mp = strtoupper(trim((string) ($this->attributes['marketplace'] ?? $this->marketplace ?? '')));
        $noRetur = trim((string) ($this->attributes['no_retur'] ?? $this->no_retur ?? ''));
        $noInv   = trim((string) ($this->attributes['no_invoice_mp'] ?? $this->no_invoice_mp ?? ''));
        $keyword = $noRetur ?: $noInv;
        if (! $keyword) {
            return null;
        }

        if ($mp === 'SH' || str_contains($mp, 'SHOPEE')) {
            if (str_starts_with(strtoupper($noRetur), 'LGS-') && $noInv !== '') {
                return 'https://seller.shopee.co.id/portal/sale/order?search=' . urlencode($noInv);
            }
            return 'https://seller.shopee.co.id/portal/sale/return?keyword=' . urlencode($keyword);
        }

        if ($mp === 'TT' || str_contains($mp, 'TIKTOK')) {
            if (str_starts_with(strtoupper($noRetur), 'LGS-') && $noInv !== '') {
                return 'https://seller-id.tiktok.com/order/detail?order_no=' . urlencode($noInv);
            }
            return 'https://seller-id.tiktok.com/order/reverse-order?search=' . urlencode($keyword);
        }

        return null;
    }

    /**
     * Scope filter pencarian & marketplace.
     */
    public function scopeFilter($query, array $filters)
    {
        $query->when($filters['search'] ?? null, function ($q, $search) {
            $term = trim((string) $search);
            if ($term === '') {
                return;
            }

            $q->where(function ($sub) use ($term) {
                $sub->where('no_invoice_baru', 'like', "%{$term}%")
                    ->orWhere('no_pesanan_baru', 'like', "%{$term}%")
                    ->orWhere('no_invoice_mp', 'like', "%{$term}%")
                    ->orWhere('no_retur', 'like', "%{$term}%")
                    ->orWhere('no_rj', 'like', "%{$term}%")
                    ->orWhere('no_pengajuan', 'like', "%{$term}%")
                    ->orWhere('nama_barang_mp', 'like', "%{$term}%")
                    ->orWhere('nama_barang_fisik', 'like', "%{$term}%")
                    ->orWhere('barcode', 'like', "%{$term}%")
                    ->orWhere('keterangan', 'like', "%{$term}%")
                    ->orWhere('tgl_banding', 'like', "%{$term}%");

                if (is_numeric($term)) {
                    $sub->orWhere('no_urut', (int) $term);
                }
            });
        });

        $query->when($filters['marketplace'] ?? null, function ($q, $mp) {
            if ($mp !== 'all' && $mp !== '') {
                $q->where('marketplace', $mp);
            }
        });

        $query->when($filters['date_from'] ?? null, function ($q, $date) {
            $q->where('tgl_terima_brg', '>=', $date);
        });

        $query->when($filters['date_to'] ?? null, function ($q, $date) {
            $q->where('tgl_terima_brg', '<=', $date);
        });

        $query->when($filters['needs_action'] ?? null, function ($q, $needsAction) {
            if ($needsAction === '1' || $needsAction === true || $needsAction === 'true') {
                $q->forStage('awaiting_appeal');
            }
        });

        $query->when($filters['stage'] ?? null, function ($q, $stage) {
            if ($stage !== 'all' && $stage !== '') {
                $q->forStage((string) $stage);
            }
        });

        return $query;
    }

    /**
     * Scope query untuk memfilter data berdasarkan workflow_stage.
     */
    public function scopeForStage($query, string $stage)
    {
        $closedStatuses = self::CLOSED_STATUSES;
        $disputedStatuses = self::API_DISPUTED_STATUSES;
        $arrivedLogistics = self::ARRIVED_LOGISTICS_STATUSES;
        $transitLogistics = self::IN_TRANSIT_LOGISTICS_STATUSES;
        $transitStatuses = self::IN_TRANSIT_RETURN_STATUSES;
        $validationStatuses = self::AWAITING_VALIDATION_STATUSES;
        $platformReviewStatuses = self::PLATFORM_REVIEW_STATUSES;
        $logisticsIssueStatuses = self::LOGISTICS_ISSUE_STATUSES;
        $logisticsIssueLog = self::LOGISTICS_ISSUE_LOGISTICS_STATUSES;

        $applyNotLogisticsIssue = function ($sub) use ($logisticsIssueStatuses, $logisticsIssueLog) {
            $sub->where(function ($w) use ($logisticsIssueStatuses) {
                $w->whereNull('return_status')
                  ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(return_status)'), $logisticsIssueStatuses);
            })
            ->where(function ($w) use ($logisticsIssueLog) {
                $w->whereNull('return_logistics_status')
                  ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(return_logistics_status)'), $logisticsIssueLog);
            });
        };

        $applyNotManualOverride = function ($sub) {
            $sub->where(function ($w) {
                $w->whereNull('dispute_action')
                  ->orWhereNotIn('dispute_action', ['no_appeal_needed', 'appeal_submitted']);
            })
            ->where(function ($w) {
                $w->whereNull('tgl_banding')
                  ->orWhere(function ($b) {
                      $b->whereRaw("LOWER(tgl_banding) NOT LIKE '%tidak perlu%'")
                        ->whereRaw("LOWER(tgl_banding) NOT LIKE '%sudah%'");
                  });
            });
        };

        if ($stage === 'no_appeal_needed') {
            return $query->where(function ($q) {
                $q->where('dispute_action', 'no_appeal_needed')
                  ->orWhereRaw("LOWER(COALESCE(tgl_banding, '')) LIKE '%tidak perlu%'");
            });
        }

        if ($stage === 'appeal_submitted') {
            return $query->where(function ($q) {
                $q->whereNull('dispute_action')
                  ->orWhere('dispute_action', '!=', 'no_appeal_needed');
            })
            ->whereRaw("LOWER(COALESCE(tgl_banding, '')) NOT LIKE '%tidak perlu%'")
            ->where(function ($q) use ($closedStatuses) {
                $q->whereNull('return_status')
                  ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(return_status)'), $closedStatuses);
            })
            ->where(function ($q) use ($disputedStatuses) {
                $q->where('dispute_action', 'appeal_submitted')
                  ->orWhereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_status, ''))"), $disputedStatuses)
                  ->orWhereRaw("LOWER(COALESCE(tgl_banding, '')) LIKE '%sudah%'");
            });
        }

        if ($stage === 'logistics_issue') {
            return $query
                ->tap($applyNotManualOverride)
                ->whereNull('tgl_terima_brg')
                ->where(function ($q) use ($closedStatuses, $disputedStatuses) {
                    $q->whereNull('return_status')
                      ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(return_status)'), array_merge($closedStatuses, $disputedStatuses));
                })
                ->where(function ($q) use ($logisticsIssueStatuses, $logisticsIssueLog) {
                    $q->whereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_status, ''))"), $logisticsIssueStatuses)
                      ->orWhereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_logistics_status, ''))"), $logisticsIssueLog);
                });
        }

        if ($stage === 'otw_office') {
            return $query
                ->tap($applyNotManualOverride)
                ->tap($applyNotLogisticsIssue)
                ->where(function ($q) use ($closedStatuses, $disputedStatuses) {
                    $q->whereNull('return_status')
                      ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(return_status)'), array_merge($closedStatuses, $disputedStatuses));
                })
                ->whereNull('tgl_terima_brg')
                ->where(function ($q) use ($arrivedLogistics) {
                    $q->whereNull('return_logistics_status')
                      ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(return_logistics_status)'), $arrivedLogistics);
                })
                ->where(function ($q) use ($validationStatuses) {
                    $q->whereNull('return_status')
                      ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(return_status)'), $validationStatuses);
                })
                ->where(function ($q) use ($transitLogistics, $transitStatuses) {
                    $q->whereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_logistics_status, ''))"), $transitLogistics)
                      ->orWhereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_status, ''))"), $transitStatuses);
                });
        }

        if ($stage === 'platform_review') {
            return $query
                ->tap($applyNotManualOverride)
                ->tap($applyNotLogisticsIssue)
                ->where(function ($q) use ($closedStatuses, $disputedStatuses) {
                    $q->whereNull('return_status')
                      ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(return_status)'), array_merge($closedStatuses, $disputedStatuses));
                })
                ->whereNull('tgl_terima_brg')
                ->where(function ($q) use ($arrivedLogistics) {
                    $q->whereNull('return_logistics_status')
                      ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(return_logistics_status)'), $arrivedLogistics);
                })
                ->where(function ($q) use ($transitLogistics) {
                    $q->whereNull('return_logistics_status')
                      ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(return_logistics_status)'), $transitLogistics);
                })
                ->whereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_status, ''))"), $platformReviewStatuses);
        }

        if ($stage === 'awaiting_appeal') {
            return $query
                ->tap($applyNotManualOverride)
                ->tap($applyNotLogisticsIssue)
                ->where(function ($q) use ($closedStatuses, $disputedStatuses) {
                    $q->whereNull('return_status')
                      ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(return_status)'), array_merge($closedStatuses, $disputedStatuses));
                })
                ->where(function ($q) use ($arrivedLogistics, $validationStatuses, $transitLogistics, $transitStatuses) {
                    // Kecualikan yang jelas-jelas sedang OTW (belum tiba di gudang/logistik)
                    $q->whereNotNull('tgl_terima_brg')
                      ->orWhereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_logistics_status, ''))"), $arrivedLogistics)
                      ->orWhereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_status, ''))"), $validationStatuses)
                      ->orWhere(function ($sub) use ($transitLogistics, $transitStatuses) {
                          $sub->whereNotIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_logistics_status, ''))"), $transitLogistics)
                              ->whereNotIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_status, ''))"), $transitStatuses);
                      });
                })
                ->where(function ($q) use ($arrivedLogistics, $platformReviewStatuses) {
                    // Status REQUESTED (Peninjauan Tim Marketplace) tidak masuk antrean Segera Ajukan Banding kecuali barang fisik sudah tiba
                    $q->whereNotNull('tgl_terima_brg')
                      ->orWhereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_logistics_status, ''))"), $arrivedLogistics)
                      ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_status, ''))"), $platformReviewStatuses);
                })
                ->where(function ($q) use ($arrivedLogistics, $validationStatuses) {
                    $q->where('needs_action', true)
                      ->orWhereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_logistics_status, ''))"), $arrivedLogistics)
                      ->orWhereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_status, ''))"), $validationStatuses)
                      ->orWhere(function ($sub) {
                          $sub->whereNotNull('tgl_terima_brg')
                              ->whereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(return_status, ''))"), ['PROCESSING', 'REQUESTED']);
                      });
                });
        }

        return $query;
    }

    /**
     * Hitung field lifecycle (logistics status, shipped_at, ETA, needs_action, dispute_action)
     * secara seragam untuk sinkronisasi Shopee maupun TikTok tanpa menghapus keputusan Admin.
     */
    public static function resolveSyncStagePayload(array $params): array
    {
        $statusUpper    = strtoupper(trim((string) ($params['return_status'] ?? '')));
        $logisticsUpper = strtoupper(trim((string) ($params['return_logistics_status'] ?? '')));
        $dueDateEpoch   = $params['due_date_epoch'] ?? null;
        $shippedEpoch   = $params['shipped_epoch'] ?? null;
        $apiEtaEpoch    = $params['api_eta_epoch'] ?? null;
        $courierName    = strtoupper(trim((string) ($params['courier'] ?? '')));
        /** @var self|null $existing */
        $existing       = $params['existing'] ?? null;

        $tz = 'Asia/Jakarta';
        $normalizeEpoch = static function ($raw): ?int {
            if (empty($raw) || ! is_numeric($raw)) {
                return null;
            }
            $val = (int) $raw;
            return $val > 9999999999 ? (int) ($val / 1000) : $val;
        };

        $shippedTs = $normalizeEpoch($shippedEpoch);
        $apiEtaTs  = $normalizeEpoch($apiEtaEpoch);
        $dueTs     = $normalizeEpoch($dueDateEpoch);

        $returnShippedAt = $shippedTs
            ? \Carbon\Carbon::createFromTimestamp($shippedTs, $tz)
            : ($existing?->return_shipped_at);

        $isClosed        = in_array($statusUpper, self::CLOSED_STATUSES, true);
        $isApiDisputed   = in_array($statusUpper, self::API_DISPUTED_STATUSES, true);
        $hasArrivedGudang = ! empty($existing?->tgl_terima_brg);
        $arrivedLogistics = in_array($logisticsUpper, self::ARRIVED_LOGISTICS_STATUSES, true);
        $awaitingVal      = in_array($statusUpper, self::AWAITING_VALIDATION_STATUSES, true);
        $inTransit        = ! $isClosed
            && ! $isApiDisputed
            && ! $hasArrivedGudang
            && ! $arrivedLogistics
            && ! $awaitingVal
            && (in_array($logisticsUpper, self::IN_TRANSIT_LOGISTICS_STATUSES, true)
                || in_array($statusUpper, self::IN_TRANSIT_RETURN_STATUSES, true));

        $estimatedArrivalAt = null;
        $arrivalEtaSource   = null;

        if ($apiEtaTs) {
            $estimatedArrivalAt = \Carbon\Carbon::createFromTimestamp($apiEtaTs, $tz);
            $arrivalEtaSource   = 'api';
        } elseif ($inTransit && $returnShippedAt) {
            $isExpress = str_contains($courierName, 'INSTANT')
                || str_contains($courierName, 'SAMEDAY')
                || str_contains($courierName, 'SAME DAY')
                || str_contains($courierName, 'GOSEND')
                || str_contains($courierName, 'GRAB');
            $estimatedArrivalAt = $returnShippedAt->copy()->addDays($isExpress ? 1 : 3);
            $arrivalEtaSource   = 'estimated_sla';
        } elseif ($existing?->estimated_arrival_at) {
            $estimatedArrivalAt = $existing->estimated_arrival_at;
            $arrivalEtaSource   = $existing->arrival_eta_source;
        }

        $existingAction = strtolower(trim((string) ($existing?->dispute_action ?? '')));
        $existingTglBanding = strtolower(trim((string) ($existing?->tgl_banding ?? '')));

        $disputeAction     = $existing?->dispute_action;
        $disputeActionAt   = $existing?->dispute_action_at;
        $disputeActionBy   = $existing?->dispute_action_by;
        $disputeActionNote = $existing?->dispute_action_note;
        $tglBanding        = $existing?->tgl_banding;

        $isLogisticsIssue = in_array($statusUpper, self::LOGISTICS_ISSUE_STATUSES, true)
            || in_array($logisticsUpper, self::LOGISTICS_ISSUE_LOGISTICS_STATUSES, true);

        if ($isClosed) {
            $needsAction = false;
        } elseif ($existingAction === 'no_appeal_needed' || str_contains($existingTglBanding, 'tidak perlu')) {
            $needsAction = false;
            $disputeAction = 'no_appeal_needed';
        } elseif ($existingAction === 'appeal_submitted' || str_contains($existingTglBanding, 'sudah') || $isApiDisputed) {
            $needsAction = false;
            $disputeAction = 'appeal_submitted';
            if ($isApiDisputed && ! $disputeActionAt) {
                $disputeActionAt = now();
                $disputeActionBy = 'Marketplace API';
            }
            if (empty($tglBanding)) {
                $tglBanding = 'Sudah Banding (' . now($tz)->format('d M Y') . ')';
            }
        } elseif ($isLogisticsIssue) {
            $needsAction = false;
        } elseif ($inTransit) {
            $needsAction = false;
        } elseif (! $hasArrivedGudang && ! $arrivedLogistics && ! $awaitingVal && in_array($statusUpper, self::PLATFORM_REVIEW_STATUSES, true)) {
            $needsAction = false;
        } else {
            $activePendingStatuses = array_merge(
                ['PROCESSING'],
                self::AWAITING_VALIDATION_STATUSES
            );
            $needsAction = in_array($statusUpper, $activePendingStatuses, true)
                || $arrivedLogistics
                || ($dueTs && $dueTs > time());
        }

        return [
            'return_logistics_status' => $logisticsUpper ?: ($existing?->return_logistics_status),
            'return_shipped_at'       => $returnShippedAt,
            'estimated_arrival_at'    => $estimatedArrivalAt,
            'arrival_eta_source'      => $arrivalEtaSource,
            'needs_action'            => $needsAction,
            'dispute_action'          => $disputeAction,
            'dispute_action_at'       => $disputeActionAt,
            'dispute_action_by'       => $disputeActionBy,
            'dispute_action_note'     => $disputeActionNote,
            'tgl_banding'             => $tglBanding,
        ];
    }

    /**
     * Deteksi apakah pesanan marketplace (TiktokOrder / ShopeeOrder) mengalami masalah
     * pengiriman/logistik (gagal kirim, dikembalikan kepada penjual, atau paket hilang)
     * yang sudah sempat keluar dari gudang.
     */
    public static function detectLogisticsIssueFromOrder(object $order): ?array
    {
        $orderStatus     = strtoupper(trim((string) ($order->order_status ?? '')));
        $logisticsStatus = strtoupper(trim((string) ($order->logistics_status ?? '')));

        $raw = $order->raw_payload ?? [];
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        } elseif (! is_array($raw)) {
            $raw = [];
        }

        $pkgList = $order->package_list_json ?? ($raw['package_list'] ?? []);
        if (is_string($pkgList)) {
            $decodedPkg = json_decode($pkgList, true);
            $pkgList = is_array($decodedPkg) ? $decodedPkg : [];
        } elseif (! is_array($pkgList)) {
            $pkgList = [];
        }

        $detectedLogisticsStatus = null;
        if (in_array($logisticsStatus, self::LOGISTICS_ISSUE_LOGISTICS_STATUSES, true)) {
            $detectedLogisticsStatus = $logisticsStatus;
        }
        $transitUpper = strtoupper(trim((string) ($raw['_transit_status'] ?? '')));
        if (! $detectedLogisticsStatus && in_array($transitUpper, self::LOGISTICS_ISSUE_LOGISTICS_STATUSES, true)) {
            $detectedLogisticsStatus = $transitUpper;
        }
        if (! $detectedLogisticsStatus) {
            foreach ($pkgList as $pkg) {
                $pkgLog = strtoupper(trim((string) ($pkg['logistics_status'] ?? $pkg['status'] ?? '')));
                if (in_array($pkgLog, self::LOGISTICS_ISSUE_LOGISTICS_STATUSES, true)) {
                    $detectedLogisticsStatus = $pkgLog;
                    break;
                }
            }
        }

        $isCancelledOrInCancel = in_array($orderStatus, ['CANCELLED', 'IN_CANCEL'], true);
        $trackingEvents = is_array($raw['_tracking_events'] ?? null) ? $raw['_tracking_events'] : [];
        $trackingTexts  = [];
        $hasCourierTracking = false;
        $latestTrackEpoch = 0;
        $latestTrackDesc  = '';
        $latestTrackStage = '';
        foreach ($trackingEvents as $ev) {
            if (! is_array($ev)) {
                continue;
            }
            $evStage = strtoupper(trim((string) ($ev['stage'] ?? $ev['logistics_status'] ?? '')));
            $evDesc  = trim((string) ($ev['description'] ?? $ev['desc'] ?? $ev['status'] ?? $ev['event'] ?? ''));
            $evTime  = (int) ($ev['update_time'] ?? $ev['time'] ?? 0);
            if ($evTime >= $latestTrackEpoch && ($evDesc !== '' || $evStage !== '')) {
                $latestTrackEpoch = $evTime;
                $latestTrackDesc  = $evDesc;
                $latestTrackStage = $evStage;
            }
            if (! $detectedLogisticsStatus && in_array($evStage, self::LOGISTICS_ISSUE_LOGISTICS_STATUSES, true)) {
                $detectedLogisticsStatus = $evStage;
            }
            if ($evDesc !== '') {
                $trackingTexts[] = $evDesc;
                $evLower = strtolower($evDesc);
                $isPrePickupOnly = str_contains($evLower, 'order placed')
                    || str_contains($evLower, 'awaiting pickup')
                    || str_contains($evLower, 'awaiting collection')
                    || str_contains($evLower, 'label created')
                    || str_contains($evLower, 'sender is preparing')
                    || str_contains($evLower, 'pesanan dibuat');
                if (! $isPrePickupOnly) {
                    $hasCourierTracking = true;
                }
            } elseif ($evStage !== '' && ! in_array($evStage, ['ORDER_PLACED', 'AWAITING_COLLECTION', 'AWAITING_PICKUP', 'READY_TO_SHIP'], true)) {
                $trackingTexts[] = $evStage;
                $hasCourierTracking = true;
            }
        }
        if ($transitUpper !== '' && ! in_array($transitUpper, ['ORDER_PLACED', 'AWAITING_COLLECTION', 'AWAITING_PICKUP', 'READY_TO_SHIP', 'FULFILLMENT_BY_SELLER'], true)) {
            $trackingTexts[] = $transitUpper;
            $hasCourierTracking = true;
        }

        $latestCheckText = strtolower(trim($latestTrackDesc . ' ' . $latestTrackStage . ' ' . $transitUpper));
        if ($latestCheckText !== '') {
            $completedExactStatuses = [
                'RETURNED', 'DELIVERED', 'RETURNED_TO_SENDER', 'RETURNED_TO_SELLER',
                'DELIVERED_TO_SENDER', 'RETURN_COMPLETED', 'RETURN_SUCCESS', 'RETURN_DELIVERED',
            ];
            $isReturnCompleted = in_array($transitUpper, $completedExactStatuses, true)
                || in_array($latestTrackStage, $completedExactStatuses, true);

            if (! $isReturnCompleted) {
                foreach ([
                    'returned to seller',
                    'returned to sender',
                    'has been returned',
                    'delivered to sender',
                    'delivered to seller',
                    'delivered_to_sender',
                    'return_completed',
                    'return completed',
                    'return signed',
                    'signed by sender',
                    'signed by seller',
                    'received by seller',
                    'paket telah dikembalikan',
                    'berhasil dikembalikan',
                    'telah dikembalikan ke pengirim',
                    'telah dikembalikan kepada penjual',
                    'diterima kembali oleh pengirim',
                    'diterima oleh penjual',
                    'diterima pengirim',
                    'paket kembali ke penjual',
                    'sudah dikembalikan',
                ] as $doneKw) {
                    if (str_contains($latestCheckText, $doneKw)) {
                        $isReturnCompleted = true;
                        break;
                    }
                }
            }

            if ($isReturnCompleted) {
                $detectedLogisticsStatus = 'LOGISTICS_RETURNED_TO_SELLER';
            } elseif (! $detectedLogisticsStatus || $detectedLogisticsStatus === 'LOGISTICS_DELIVERY_FAILED') {
                foreach ([
                    'returning to sender',
                    'returning to seller',
                    'return_to_sender',
                    'return to sender',
                    'return to seller',
                    'sedang dikembalikan',
                    'dalam proses pengembalian',
                    'dikembalikan kepada penjual',
                    'dikembalikan ke penjual',
                ] as $retKw) {
                    if (str_contains($latestCheckText, $retKw)) {
                        $detectedLogisticsStatus = 'LOGISTICS_RETURNING_TO_SELLER';
                        break;
                    }
                }
            }
        }

        $hasPickedUpPackageStatus = in_array($logisticsStatus, ['LOGISTICS_PICKUP_DONE', 'LOGISTICS_DELIVERY_DONE', 'LOGISTICS_DELIVERED'], true);
        if (! $hasPickedUpPackageStatus) {
            foreach ($pkgList as $pkg) {
                $pkgLog = strtoupper(trim((string) ($pkg['logistics_status'] ?? $pkg['status'] ?? '')));
                if (in_array($pkgLog, ['LOGISTICS_PICKUP_DONE', 'LOGISTICS_DELIVERY_DONE', 'LOGISTICS_DELIVERED'], true)) {
                    $hasPickedUpPackageStatus = true;
                    break;
                }
            }
        }

        $hasCourierPickup = ! empty($raw['collection_time'])
            || ! empty($raw['delivery_time'])
            || ! empty($raw['pickup_done_time'])
            || $hasPickedUpPackageStatus
            || $hasCourierTracking;

        $reasonParts = array_filter([
            $order->cancel_reason ?? null,
            $order->buyer_cancel_reason ?? null,
            $raw['cancel_reason'] ?? null,
            $raw['buyer_cancel_reason'] ?? null,
            $raw['cancellation']['cancel_reason'] ?? null,
            $raw['order_substatus'] ?? null,
            $raw['reverse_logistics_status'] ?? null,
            $trackingTexts[0] ?? null,
        ]);
        $reasonText = trim(implode(' | ', array_unique(array_map('strval', $reasonParts))));
        $reasonLower = strtolower($reasonText . ' ' . implode(' ', $trackingTexts));

        $isPrePickupOrUnpaidCancel = ! $hasCourierPickup && (
            str_contains($reasonLower, 'unpaid')
            || str_contains($reasonLower, 'belum bayar')
            || str_contains($reasonLower, 'payment method')
            || str_contains($reasonLower, 'metode pembayaran')
            || str_contains($reasonLower, 'payment failed')
            || str_contains($reasonLower, 'pembayaran')
            || str_contains($reasonLower, 'pembeli membatalkan')
            || str_contains($reasonLower, 'buyer cancelled')
            || str_contains($reasonLower, 'need to change')
            || str_contains($reasonLower, 'change address')
            || str_contains($reasonLower, 'ubah alamat')
            || str_contains($reasonLower, 'ubah pesanan')
            || str_contains($reasonLower, 'failed to ship')
            || str_contains($reasonLower, 'didn\'t ship')
            || str_contains($reasonLower, 'telat kirim')
            || str_contains($reasonLower, 'auto cancel')
        );

        $hasFailureKeyword = false;
        if ($isCancelledOrInCancel && ! empty($order->tracking_number) && $reasonLower !== '') {
            foreach ([
                'delivery failed',
                'failed delivery',
                'delivery attempt',
                'unable to deliver',
                'pengiriman paket gagal',
                'pengantaran gagal',
                'gagal kirim',
                'gagal terkirim',
                'tidak terkirim',
                'undeliverable',
                'package lost',
                'paket hilang',
                'returned to seller',
                'return to seller',
                'return_to_sender',
                'package_returned',
                'package return',
                'dikembalikan kepada penjual',
                'dikembalikan ke penjual',
                'buyer refused',
                'receiver refused',
                'ditolak pembeli',
            ] as $kw) {
                if (str_contains($reasonLower, $kw)) {
                    $hasFailureKeyword = true;
                    break;
                }
            }
        }

        $hardFailureStatuses = self::LOGISTICS_ISSUE_LOGISTICS_STATUSES;
        $qualifies = false;

        if ($detectedLogisticsStatus && in_array($detectedLogisticsStatus, $hardFailureStatuses, true)) {
            $qualifies = true;
        } elseif ($isCancelledOrInCancel && $hasCourierPickup && ! empty($order->tracking_number)) {
            $qualifies = true;
        } elseif ($hasFailureKeyword && ! $isPrePickupOrUnpaidCancel) {
            $qualifies = true;
        }

        if (! $qualifies) {
            return null;
        }

        $latestEventEpoch = max(
            $latestTrackEpoch,
            is_numeric($raw['cancel_time'] ?? null) ? (int) $raw['cancel_time'] : 0,
            is_numeric($raw['update_time'] ?? null) ? (int) $raw['update_time'] : 0
        );

        $shippedEpoch = ($latestEventEpoch > 0 ? $latestEventEpoch : null)
            ?? ($raw['collection_time'] ?? null)
            ?? ($raw['pickup_done_time'] ?? null)
            ?? ($raw['rts_time'] ?? null)
            ?? ($order->shipping_arranged_at?->timestamp ?? null)
            ?? ($order->order_created_at?->timestamp ?? time());

        $displayReason = $latestTrackDesc !== '' && ! str_contains($reasonText, $latestTrackDesc)
            ? ($reasonText !== '' ? "{$reasonText} — {$latestTrackDesc}" : $latestTrackDesc)
            : $reasonText;

        return [
            'logistics_status' => $detectedLogisticsStatus ?: 'LOGISTICS_DELIVERY_FAILED',
            'shipped_epoch'    => is_numeric($shippedEpoch) ? (int) $shippedEpoch : time(),
            'reason'           => $displayReason !== '' ? $displayReason : 'Pengantaran gagal / Dikembalikan kepada penjual',
        ];
    }

    /**
     * Sinkronkan 1 pesanan gagal kirim / masalah logistik ke cut_off_returns
     * agar terpantau di tab Masalah Logistik tanpa menimpa retur reguler.
     */
    public static function syncLogisticsIssueOrder(string $channel, object $order, int &$lastNoUrut): string
    {
        $detected = self::detectLogisticsIssueFromOrder($order);
        if (! $detected) {
            return 'skipped';
        }

        $orderSn = trim((string) ($order->order_sn ?? ''));
        if ($orderSn === '') {
            return 'skipped';
        }

        $hasRegularReturn = self::where('marketplace', $channel)
            ->where('no_invoice_mp', $orderSn)
            ->where(function ($q) {
                $q->whereNull('no_retur')
                  ->orWhere('no_retur', 'not like', 'LGS-%');
            })
            ->exists();

        if ($hasRegularReturn) {
            return 'skipped';
        }

        $items = $order->items_json ?? [];
        if (is_string($items)) {
            $decodedItems = json_decode($items, true);
            $items = is_array($decodedItems) ? $decodedItems : [];
        } elseif (! is_array($items)) {
            $items = [];
        }

        $totalQty = 0;
        $productNames = [];
        foreach ($items as $item) {
            $qty = (int) ($item['quantity'] ?? $item['model_quantity_purchased'] ?? $item['qty'] ?? 1);
            $totalQty += max(1, $qty);
            $name = $item['sku']
                ?? $item['seller_sku']
                ?? $item['item_sku']
                ?? $item['model_sku']
                ?? $item['name']
                ?? $item['product_name']
                ?? $item['item_name']
                ?? null;
            if (! empty($name)) {
                $productNames[] = trim((string) $name);
            }
        }
        $productLabel = ! empty($productNames)
            ? implode(', ', array_slice(array_unique($productNames), 0, 3))
            : "Produk {$channel} ({$orderSn})";
        $totalQty = $totalQty > 0 ? $totalQty : 1;

        $orderDate = $order->order_created_at
            ? \Carbon\Carbon::parse($order->order_created_at)->timezone('Asia/Jakarta')->format('Y-m-d')
            : now('Asia/Jakarta')->format('Y-m-d');

        $carrier = trim((string) ($order->shipping_carrier ?? ''));
        $resi    = trim((string) ($order->tracking_number ?? ''));
        $notePrefix = $carrier !== '' ? "[Masalah Logistik - {$carrier}]" : '[Masalah Logistik]';
        $keterangan = "{$notePrefix} {$detected['reason']}";

        $existing = self::where('marketplace', $channel)
            ->where('no_invoice_mp', $orderSn)
            ->first();

        $stagePayload = self::resolveSyncStagePayload([
            'return_status'           => 'LOGISTICS_RETURN',
            'return_logistics_status' => $detected['logistics_status'],
            'shipped_epoch'           => $detected['shipped_epoch'],
            'courier'                 => $carrier,
            'existing'                => $existing,
        ]);

        if ($existing) {
            $updates = array_merge([
                'return_status' => 'LOGISTICS_RETURN',
                'keterangan'    => $keterangan,
                'barcode'       => $resi !== '' ? $resi : ($existing->barcode ?: $carrier),
                'refund_amount' => $existing->refund_amount ?? ($order->total_amount ?? null),
            ], $stagePayload);

            if ((empty($existing->nama_barang_mp) || str_starts_with((string) $existing->nama_barang_mp, 'Produk '))
                && ! str_starts_with($productLabel, 'Produk ')) {
                $updates['nama_barang_mp'] = $productLabel;
            }

            $existing->update($updates);
            return 'updated';
        }

        $lastNoUrut++;
        self::create(array_merge([
            'no_urut'        => $lastNoUrut,
            'marketplace'    => $channel,
            'tgl_input_mp'   => $orderDate,
            'nama_barang_mp' => $productLabel,
            'jml_produk_mp'  => $totalQty,
            'no_invoice_mp'  => $orderSn,
            'no_retur'       => "LGS-{$channel}-{$orderSn}",
            'tgl_rj'         => $orderDate,
            'keterangan'     => $keterangan,
            'barcode'        => $resi !== '' ? $resi : $carrier,
            'return_status'  => 'LOGISTICS_RETURN',
            'refund_amount'  => $order->total_amount ?? null,
        ], $stagePayload));

        return 'created';
    }

    /**
     * Bersihkan record otomatis LGS-% yang berasal dari pembatalan pra-pickup
     * sekaligus perbarui status & waktu kejadian terakhir berdasarkan data order yang tersimpan.
     */
    public static function pruneFalseLogisticsIssues(): int
    {
        $lgsRows = self::where('no_retur', 'like', 'LGS-%')
            ->whereNull('tgl_terima_brg')
            ->whereNull('dispute_action')
            ->get(['id', 'marketplace', 'no_invoice_mp', 'return_logistics_status', 'return_shipped_at']);

        if ($lgsRows->isEmpty()) {
            return 0;
        }

        $byChannel = $lgsRows->groupBy(fn ($r) => strtoupper(trim((string) $r->marketplace)));
        $deleteIds = [];
        $syncRows = static function ($rows, $ordersBySn) use (&$deleteIds): void {
            foreach ($rows as $row) {
                $order = $ordersBySn->get($row->no_invoice_mp);
                if (! $order) {
                    continue;
                }
                $detected = self::detectLogisticsIssueFromOrder($order);
                if ($detected === null) {
                    $deleteIds[] = $row->id;
                    continue;
                }
                $newStatus = $detected['logistics_status'];
                $newShippedAt = \Carbon\Carbon::createFromTimestamp((int) $detected['shipped_epoch'], 'Asia/Jakarta');
                $statusChanged = strtoupper((string) $row->return_logistics_status) !== $newStatus;
                $timeChanged = ! $row->return_shipped_at || $row->return_shipped_at->timestamp !== $newShippedAt->timestamp;
                if ($statusChanged || $timeChanged) {
                    $row->update([
                        'return_logistics_status' => $newStatus,
                        'return_shipped_at'       => $newShippedAt,
                    ]);
                }
            }
        };

        if ($byChannel->has('SH') && class_exists(ShopeeOrder::class)) {
            $shRows = $byChannel->get('SH');
            $shOrders = ShopeeOrder::whereIn('order_sn', $shRows->pluck('no_invoice_mp')->filter()->all())
                ->get()
                ->keyBy('order_sn');
            $syncRows($shRows, $shOrders);
        }

        if ($byChannel->has('TT') && class_exists(TiktokOrder::class)) {
            $ttRows = $byChannel->get('TT');
            $ttOrders = TiktokOrder::whereIn('order_sn', $ttRows->pluck('no_invoice_mp')->filter()->all())
                ->get()
                ->keyBy('order_sn');
            $syncRows($ttRows, $ttOrders);
        }

        if (empty($deleteIds)) {
            return 0;
        }

        return (int) self::whereIn('id', $deleteIds)->forceDelete();
    }
}

