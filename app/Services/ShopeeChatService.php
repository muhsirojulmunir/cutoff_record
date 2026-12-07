<?php

namespace App\Services;

use App\Models\ShopeeAccount;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class ShopeeChatService
{
    private string $host = 'https://partner.shopeemobile.com';

    public function __construct(
        private readonly ShopeeSyncService $syncService,
    ) {}

    /**
     * Generate standard Shopee V2 signature for Shop APIs.
     */
    public function generateSign(int $partnerId, string $path, int $timestamp, string $accessToken, int $shopId, string $partnerKey): string
    {
        $baseStr = sprintf('%s%s%s%s%s', $partnerId, $path, $timestamp, $accessToken, $shopId);
        return hash_hmac('sha256', $baseStr, $partnerKey);
    }

    /**
     * Ambil daftar percakapan chat pembeli dari Shopee Seller Chat Open API (prioritas chat terbaru).
     *
     * @return array{success: bool, conversations: array, next_cursor?: string|null, direction?: string, error?: string, message?: string}
     */
    public function getConversationList(ShopeeAccount $account, string $type = 'all', int $pageSize = 20, ?string $cursor = null): array
    {
        try {
            $account = $this->syncService->getValidTokenAccount($account);

            if (! empty($cursor)) {
                return $this->fetchConversationPage($account, $type, $pageSize, 'older', $cursor);
            }

            // 1. Shopee v2.sellerchat.get_conversation_list:
            //    direction='older' tanpa cursor (atau dari timestamp sekarang) mengambil chat terbaru ke lama.
            //    direction='latest' tanpa cursor (dari 0) sering mengembalikan chat paling awal (tahun lama).
            $best = $this->fetchConversationPage($account, $type, $pageSize, 'older');
            $bestMaxTs = $this->maxConversationTimestampSec($best['conversations'] ?? []);
            $recentCutoff = time() - (180 * 86400);

            if (! $best['success'] || empty($best['conversations']) || $bestMaxTs < $recentCutoff) {
                $nowNano = (string) ((time() + 300) * 1_000_000_000);
                $olderFromNow = $this->fetchConversationPage($account, $type, $pageSize, 'older', $nowNano);
                $olderMaxTs = $this->maxConversationTimestampSec($olderFromNow['conversations'] ?? []);
                if ($olderFromNow['success'] && ! empty($olderFromNow['conversations']) && (! $best['success'] || empty($best['conversations']) || $olderMaxTs > $bestMaxTs)) {
                    $best = $olderFromNow;
                    $bestMaxTs = $olderMaxTs;
                }
            }

            if (! $best['success'] || empty($best['conversations']) || $bestMaxTs < $recentCutoff) {
                $thirtyDaysAgoNano = (string) (strtotime('-30 days') * 1_000_000_000);
                $latestRecent = $this->fetchConversationPage($account, $type, $pageSize, 'latest', $thirtyDaysAgoNano);
                $latestRecentMaxTs = $this->maxConversationTimestampSec($latestRecent['conversations'] ?? []);
                if ($latestRecent['success'] && ! empty($latestRecent['conversations']) && (! $best['success'] || empty($best['conversations']) || $latestRecentMaxTs > $bestMaxTs)) {
                    $best = $latestRecent;
                    $bestMaxTs = $latestRecentMaxTs;
                }
            }

            if (! $best['success'] || empty($best['conversations'])) {
                $fallbackLatest = $this->fetchConversationPage($account, $type, $pageSize, 'latest');
                if ($fallbackLatest['success'] && (! $best['success'] || ! empty($fallbackLatest['conversations']))) {
                    $best = $fallbackLatest;
                }
            }

            return $best;
        } catch (\Throwable $e) {
            Log::warning('ShopeeChatService getConversationList exception: ' . $e->getMessage());
            return [
                'success'       => false,
                'error'         => 'EXCEPTION',
                'message'       => $e->getMessage(),
                'conversations' => [],
            ];
        }
    }

    /**
     * Panggil satu halaman get_conversation_list dengan parameter direction & cursor tertentu.
     */
    private function fetchConversationPage(ShopeeAccount $account, string $type, int $pageSize, string $direction, ?string $cursor = null): array
    {
        $path = '/api/v2/sellerchat/get_conversation_list';
        $timestamp = time();

        $partnerId = (int) $account->partner_id;
        $shopId = (int) $account->shop_id;
        $accessToken = (string) $account->access_token;
        $partnerKey = (string) $account->partner_key;

        $sign = $this->generateSign($partnerId, $path, $timestamp, $accessToken, $shopId, $partnerKey);

        $queryParams = [
            'partner_id'   => $partnerId,
            'timestamp'    => $timestamp,
            'sign'         => $sign,
            'access_token' => $accessToken,
            'shop_id'      => $shopId,
            'page_size'    => $pageSize,
            'direction'    => $direction,
            'type'         => in_array($type, ['all', 'unread', 'pinned'], true) ? $type : 'all',
        ];
        if (! empty($cursor)) {
            $queryParams['next_timestamp_nano'] = $cursor;
        }

        $url = $this->host . $path . '?' . http_build_query($queryParams);

        $response = Http::timeout(15)
            ->withHeaders(['Content-Type' => 'application/json'])
            ->get($url);

        $res = $response->json();

        if (! $response->successful() || ! empty($res['error'])) {
            $errMsg = $res['message'] ?? $res['error'] ?? 'Gagal mengambil percakapan Shopee Chat.';
            Log::warning("ShopeeChatService getConversationList ({$direction}) notice: " . $errMsg);
            return [
                'success'       => false,
                'error'         => $res['error'] ?? 'HTTP_' . $response->status(),
                'message'       => $errMsg,
                'direction'     => $direction,
                'conversations' => [],
            ];
        }

        $conversations = $res['response']['conversations']
            ?? $res['response']['conversation_list']
            ?? [];
        $nextCursor = $res['response']['page_result']['next_cursor']['next_timestamp_nano']
            ?? $res['response']['page_info']['next_timestamp_nano']
            ?? $res['response']['page_result']['next_cursor_scroll_id']
            ?? $res['response']['next_cursor']
            ?? null;

        return [
            'success'       => true,
            'direction'     => $direction,
            'conversations' => is_array($conversations) ? $conversations : [],
            'next_cursor'   => $nextCursor !== null ? (string) $nextCursor : null,
        ];
    }

    /**
     * Normalisasi Unix timestamp (detik / ms / us / ns) menjadi detik integer dalam batas MySQL TIMESTAMP.
     */
    public static function normalizeTimestampSeconds(mixed $raw): int
    {
        if (! is_numeric($raw)) {
            return 0;
        }

        $val = (float) $raw;
        if ($val >= 1e17) {
            $val /= 1_000_000_000;
        } elseif ($val >= 1e14) {
            $val /= 1_000_000;
        } elseif ($val >= 1e11) {
            $val /= 1_000;
        }

        $sec = (int) floor($val);
        return ($sec >= 946684800 && $sec <= 2147483647) ? $sec : 0;
    }

    /**
     * Ambil epoch detik terbesar dari daftar percakapan untuk memilih hasil paling baru.
     */
    private function maxConversationTimestampSec(array $conversations): int
    {
        $max = 0;
        foreach ($conversations as $conv) {
            if (! is_array($conv)) {
                continue;
            }
            $sec = self::normalizeTimestampSeconds(
                $conv['last_message_timestamp'] ?? $conv['latest_message_timestamp'] ?? 0
            );
            if ($sec > $max) {
                $max = $sec;
            }
        }
        return $max;
    }

    /**
     * Ambil riwayat pesan dalam satu percakapan chat Shopee.
     *
     * @return array{success: bool, messages: array, next_cursor?: string, error?: string, message?: string}
     */
    public function getMessages(ShopeeAccount $account, string $conversationId, int $pageSize = 25, ?string $cursor = null): array
    {
        try {
            $account = $this->syncService->getValidTokenAccount($account);
            $path = '/api/v2/sellerchat/get_message';
            $timestamp = time();

            $partnerId = (int) $account->partner_id;
            $shopId = (int) $account->shop_id;
            $accessToken = (string) $account->access_token;
            $partnerKey = (string) $account->partner_key;

            $sign = $this->generateSign($partnerId, $path, $timestamp, $accessToken, $shopId, $partnerKey);

            $queryParams = [
                'partner_id'      => $partnerId,
                'timestamp'       => $timestamp,
                'sign'            => $sign,
                'access_token'    => $accessToken,
                'shop_id'         => $shopId,
                'conversation_id' => $conversationId,
                'page_size'       => $pageSize,
            ];
            if (! empty($cursor)) {
                $queryParams['offset_scroll_id'] = $cursor;
            }

            $url = $this->host . $path . '?' . http_build_query($queryParams);

            $response = Http::timeout(15)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->get($url);

            $res = $response->json();

            if (! $response->successful() || ! empty($res['error'])) {
                $errMsg = $res['message'] ?? $res['error'] ?? 'Gagal mengambil pesan Shopee.';
                Log::warning('ShopeeChatService getMessages notice: ' . $errMsg);
                return [
                    'success'  => false,
                    'error'    => $res['error'] ?? 'HTTP_' . $response->status(),
                    'message'  => $errMsg,
                    'messages' => [],
                ];
            }

            $messages = $res['response']['messages']
                ?? $res['response']['message_list']
                ?? [];
            $nextCursor = $res['response']['page_result']['next_scroll_id']
                ?? $res['response']['page_info']['next_cursor']
                ?? null;

            return [
                'success'     => true,
                'messages'    => $messages,
                'next_cursor' => $nextCursor,
            ];
        } catch (\Throwable $e) {
            Log::warning('ShopeeChatService getMessages exception: ' . $e->getMessage());
            return [
                'success'  => false,
                'error'    => 'EXCEPTION',
                'message'  => $e->getMessage(),
                'messages' => [],
            ];
        }
    }

    /**
     * Kirim pesan teks ke pembeli Shopee via Seller Chat API.
     *
     * @return array{success: bool, message_id?: string, error?: string, message?: string}
     */
    public function sendMessage(ShopeeAccount $account, int|string $toId, string $text): array
    {
        try {
            $account = $this->syncService->getValidTokenAccount($account);
            $path = '/api/v2/sellerchat/send_message';
            $timestamp = time();

            $partnerId = (int) $account->partner_id;
            $shopId = (int) $account->shop_id;
            $accessToken = (string) $account->access_token;
            $partnerKey = (string) $account->partner_key;

            $sign = $this->generateSign($partnerId, $path, $timestamp, $accessToken, $shopId, $partnerKey);

            $queryParams = [
                'partner_id'   => $partnerId,
                'timestamp'    => $timestamp,
                'sign'         => $sign,
                'access_token' => $accessToken,
                'shop_id'      => $shopId,
            ];

            $bodyPayload = [
                'to_id'        => (int) $toId,
                'message_type' => 'text',
                'content'      => [
                    'text' => trim($text),
                ],
            ];

            $url = $this->host . $path . '?' . http_build_query($queryParams);

            $response = Http::timeout(20)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->post($url, $bodyPayload);

            $res = $response->json();

            if (! $response->successful() || ! empty($res['error'])) {
                $errMsg = $res['message'] ?? $res['error'] ?? 'Gagal mengirim pesan chat ke Shopee.';
                Log::warning('ShopeeChatService sendMessage notice: ' . $errMsg);
                return [
                    'success' => false,
                    'error'   => $res['error'] ?? 'HTTP_' . $response->status(),
                    'message' => $errMsg,
                ];
            }

            $messageId = $res['response']['message_id'] ?? null;

            return [
                'success'    => true,
                'message_id' => $messageId,
                'message'    => 'Pesan berhasil terkirim ke pembeli Shopee.',
            ];
        } catch (\Throwable $e) {
            Log::warning('ShopeeChatService sendMessage exception: ' . $e->getMessage());
            return [
                'success' => false,
                'error'   => 'EXCEPTION',
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Tandai percakapan Shopee sebagai terbaca.
     */
    public function readConversation(ShopeeAccount $account, string $conversationId, ?string $lastReadMessageId = null): array
    {
        try {
            $account = $this->syncService->getValidTokenAccount($account);
            $path = '/api/v2/sellerchat/read_conversation';
            $timestamp = time();

            $partnerId = (int) $account->partner_id;
            $shopId = (int) $account->shop_id;
            $accessToken = (string) $account->access_token;
            $partnerKey = (string) $account->partner_key;

            $sign = $this->generateSign($partnerId, $path, $timestamp, $accessToken, $shopId, $partnerKey);

            $queryParams = [
                'partner_id'   => $partnerId,
                'timestamp'    => $timestamp,
                'sign'         => $sign,
                'access_token' => $accessToken,
                'shop_id'      => $shopId,
            ];

            $bodyPayload = [
                'conversation_id' => $conversationId,
            ];
            if (! empty($lastReadMessageId)) {
                $bodyPayload['last_read_message_id'] = $lastReadMessageId;
            }

            $url = $this->host . $path . '?' . http_build_query($queryParams);

            $response = Http::timeout(10)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->post($url, $bodyPayload);

            return [
                'success' => $response->successful(),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'error'   => $e->getMessage(),
            ];
        }
    }

    /**
     * Hitung total percakapan yang belum dibaca dari Shopee.
     */
    public function getUnreadConversationCount(ShopeeAccount $account): int
    {
        try {
            $account = $this->syncService->getValidTokenAccount($account);
            $path = '/api/v2/sellerchat/get_unread_conversation_count';
            $timestamp = time();

            $partnerId = (int) $account->partner_id;
            $shopId = (int) $account->shop_id;
            $accessToken = (string) $account->access_token;
            $partnerKey = (string) $account->partner_key;

            $sign = $this->generateSign($partnerId, $path, $timestamp, $accessToken, $shopId, $partnerKey);

            $queryParams = [
                'partner_id'   => $partnerId,
                'timestamp'    => $timestamp,
                'sign'         => $sign,
                'access_token' => $accessToken,
                'shop_id'      => $shopId,
            ];

            $url = $this->host . $path . '?' . http_build_query($queryParams);
            $response = Http::timeout(10)->get($url);
            $res = $response->json();

            return (int) ($res['response']['unread_conversation_count'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }
}

