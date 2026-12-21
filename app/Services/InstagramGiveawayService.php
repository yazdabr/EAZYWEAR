<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class InstagramGiveawayService
{
    private string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = 'https://graph.facebook.com/' . config('services.instagram.graph_version', 'v26.0');
    }

    public function fetchCommentsForPost(string $permalink): array
    {
        $token = config('services.instagram.access_token');
        $userId = config('services.instagram.user_id');

        if (!$token || !$userId) {
            throw new RuntimeException('Konfigurasi Instagram belum lengkap.');
        }

        $target = $this->normalizePermalink($permalink);
        $mediaId = $this->findMediaId($userId, $token, $target);

        if (!$mediaId) {
            throw new RuntimeException(
                'Postingan tidak ditemukan pada akun Instagram yang terhubung.'
            );
        }

        $comments = [];
        $seenCommentIds = [];

        $rawMainComments = 0;
        $rawReplies = 0;
        $importedMainComments = 0;
        $importedReplies = 0;
        $missingUsername = 0;
        $emptyText = 0;
        $excludedComments = 0;
        $duplicateComments = 0;
        $mainPages = 0;
        $replyPages = 0;

        $appendComment = function (array $item, string $type) use (
            &$comments,
            &$seenCommentIds,
            &$importedMainComments,
            &$importedReplies,
            &$missingUsername,
            &$emptyText,
            &$excludedComments,
            &$duplicateComments
        ) {
            $id = (string) ($item['id'] ?? '');

            // Hindari komentar yang sama masuk lebih dari satu kali.
            if ($id !== '') {
                if (isset($seenCommentIds[$id])) {
                    $duplicateComments++;
                    return;
                }

                $seenCommentIds[$id] = true;
            }

            $username = $item['username']
                ?? $item['from']['username']
                ?? null;

            $text = trim((string) ($item['text'] ?? ''));

            $hasUsername = !empty($username);
            $hasText = $text !== '';

            if (!$hasUsername) {
                $missingUsername++;
            }

            if (!$hasText) {
                $emptyText++;
            }

            if (!$hasUsername || !$hasText) {
                $excludedComments++;
                return;
            }

            $comments[] = [
                'username' => ltrim($username, '@'),
                'text' => $text,
                'id' => $id !== '' ? $id : null,
                'created_at' => $item['timestamp'] ?? null,
                'comment_type' => $type,
            ];

            if ($type === 'reply') {
                $importedReplies++;
            } else {
                $importedMainComments++;
            }
        };

        // Gunakan ordered_comments agar komentar utama yang sebelumnya
        // tidak ditemukan oleh endpoint /comments tetap dapat diambil.
        $url = $this->baseUrl . '/' . $mediaId . '/ordered_comments';

        $params = [
            'fields' => 'id,text,username,timestamp,replies{id,text,username,timestamp}',
            'limit' => 100,
            'access_token' => $token,
        ];

        $hasNext = true;
        $stopReason = 'unknown';

        while ($hasNext && count($comments) < 50000 && $mainPages < 1000) {
            $response = $this->request($url, $params);
            $mainPages++;

            $pageData = $response['data'] ?? [];
            $nextUrl = data_get($response, 'paging.next');
            $afterCursor = data_get($response, 'paging.cursors.after');

            Log::info('Instagram Giveaway pagination page', [
                'page' => $mainPages,
                'items_received' => count($pageData),
                'has_next' => !empty($nextUrl),
                'has_after_cursor' => !empty($afterCursor),
                'first_comment_id' => data_get($pageData, '0.id'),
                'last_comment_id' => data_get($pageData, (string) (count($pageData) - 1) . '.id'),
                'reply_counts' => array_map(
                    fn ($item) => count(data_get($item, 'replies.data', [])),
                    $pageData
                ),
            ]);

            $pageData = $response['data'] ?? [];
            $rawMainComments += count($pageData);

            foreach ($pageData as $comment) {
                $appendComment($comment, 'main');

                // Ambil balasan dari halaman pertama field expansion.
                $replyData = data_get($comment, 'replies.data', []);
                $rawReplies += count($replyData);

                foreach ($replyData as $reply) {
                    $appendComment($reply, 'reply');
                }

                // Ambil halaman lanjutan balasan jika tersedia.
                $replyAfter = data_get($comment, 'replies.paging.cursors.after');

                $hasMoreReplies = !empty(data_get($comment, 'replies.paging.next'))
                    && !empty($replyAfter);

                $replyPage = 0;

                while (
                    $hasMoreReplies
                    && count($comments) < 50000
                    && $replyPage < 100
                ) {
                    $replyPage++;
                    $replyPages++;

                    $replyResponse = $this->request(
                        $this->baseUrl . '/' . $comment['id'] . '/replies',
                        [
                            'fields' => 'id,text,username,timestamp',
                            'limit' => 100,
                            'access_token' => $token,
                            'after' => $replyAfter,
                        ],
                        'comment_replies_page_' . $replyPage
                    );

                    $nextReplies = $replyResponse['data'] ?? [];
                    $rawReplies += count($nextReplies);

                    foreach ($nextReplies as $reply) {
                        $appendComment($reply, 'reply');
                    }

                    $replyAfter = data_get(
                        $replyResponse,
                        'paging.cursors.after'
                    );

                    $hasMoreReplies = !empty(
                        data_get($replyResponse, 'paging.next')
                    ) && !empty($replyAfter);
                }
            }

            // Pagination komentar utama menggunakan cursor.
            $after = $response['paging']['cursors']['after'] ?? null;

            $hasNext = !empty($response['paging']['next'])
                && !empty($after);

            if ($hasNext) {
                $params = [
                    'fields' => 'id,text,username,timestamp,replies{id,text,username,timestamp}',
                    'limit' => 100,
                    'access_token' => $token,
                    'after' => $after,
                ];
            } else {
                $stopReason = !empty($response['paging']['next'])
                    ? 'next_url_without_cursor'
                    : 'no_next_page';
            }
        }

        if (count($comments) >= 50000) {
            $stopReason = 'safety_limit_reached';
        } elseif ($mainPages >= 1000 && $hasNext) {
            $stopReason = 'main_page_limit_reached';
        }

        $summary = [
            'main_pages_fetched' => $mainPages,
            'reply_pages_fetched' => $replyPages,
            'raw_main_comments' => $rawMainComments,
            'raw_replies' => $rawReplies,
            'imported_main_comments' => $importedMainComments,
            'imported_replies' => $importedReplies,
            'total_imported' => count($comments),
            'duplicate_comments' => $duplicateComments,
            'missing_username' => $missingUsername,
            'empty_text' => $emptyText,
            'excluded_comments' => $excludedComments,
            'stop_reason' => $stopReason,
        ];

        Log::info('Instagram Giveaway comments and replies diagnostics', [
            'media_id' => $mediaId,
            'api_version' => config('services.instagram.graph_version'),
            ...$summary,
        ]);

        return [
            'media_id' => $mediaId,
            'comments' => $comments,
            'total' => count($comments),
            'summary' => $summary,
        ];
    }

    private function findMediaId(string $userId, string $token, string $target): ?string
    {
        $url = $this->baseUrl . '/' . $userId . '/media';

        $params = [
            'fields' => 'id,permalink',
            'limit' => 100,
            'access_token' => $token,
        ];

        $page = 0;
        $maxPages = 100;

        do {
            $page++;

            $response = $this->request(
                $url,
                $params,
                'find_media_page_' . $page
            );

            foreach ($response['data'] ?? [] as $media) {
                if (
                    !empty($media['permalink']) &&
                    $this->normalizePermalink($media['permalink']) === $target
                ) {
                    return $media['id'] ?? null;
                }
            }

            $after = data_get($response, 'paging.cursors.after');
            $hasNext = !empty($response['paging']['next']) && !empty($after);

            if ($hasNext && $page < $maxPages) {
                $params = [
                    'fields' => 'id,permalink',
                    'limit' => 100,
                    'access_token' => $token,
                    'after' => $after,
                ];
            } else {
                $hasNext = false;
            }
        } while ($hasNext);

        return null;
    }

    private function request(
        string $url,
        array $params = [],
        string $operation = 'instagram_graph_request'
    ): array {
        $response = Http::acceptJson()
            ->timeout(45)
            ->get($url, $params);

        $data = $response->json();

        if (!$response->successful()) {
            $errorDetails = [
                'operation' => $operation,
                'http_status' => $response->status(),
                'endpoint' => parse_url($url, PHP_URL_PATH),
                'parameter_names' => array_keys($params),
                'graph_error_code' => data_get($data, 'error.code'),
                'graph_error_subcode' => data_get($data, 'error.error_subcode'),
                'graph_error_type' => data_get($data, 'error.type'),
                'graph_error_message' => data_get($data, 'error.message'),
                'fbtrace_id' => data_get($data, 'error.fbtrace_id'),
            ];

            Log::error('Instagram Graph API request failed', $errorDetails);

            $message = data_get(
                $data,
                'error.message',
                'Permintaan ke Instagram Graph API gagal.'
            );

            $code = data_get($data, 'error.code');

            throw new RuntimeException(
                $message . ($code ? ' (kode ' . $code . ')' : '')
            );
        }

        return is_array($data) ? $data : [];
    }

    private function normalizePermalink(string $url): string
    {
        $parts = parse_url(trim($url));

        if (
            !is_array($parts) ||
            !in_array(
                strtolower($parts['host'] ?? ''),
                ['instagram.com', 'www.instagram.com', 'm.instagram.com'],
                true
            )
        ) {
            throw ValidationException::withMessages([
                'post_url' => 'Masukkan link postingan Instagram yang valid.',
            ]);
        }

        $path = $parts['path'] ?? '';

        if (!preg_match('~/(p|reel|tv)/([^/?#]+)/?~i', $path, $matches)) {
            throw ValidationException::withMessages([
                'post_url' => 'Link postingan Instagram tidak valid.',
            ]);
        }

        return 'https://www.instagram.com/'
            . strtolower($matches[1])
            . '/'
            . $matches[2]
            . '/';
    }
}
