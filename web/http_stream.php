<?php
/** Read status and body from the same HTTP response, including error responses. */
function eablage_http_lesen(string $url, array $options, int $limit = -1): array
{
    $stream = @fopen($url, 'rb', false, stream_context_create(['http' => $options]));
    if ($stream === false) return [false, null];
    try {
        $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $status = preg_match('~^HTTP/\S+ (\d{3})\b~', $headers[0] ?? '', $match) ? (int)$match[1] : null;
        return [stream_get_contents($stream, $limit), $status];
    } finally {
        fclose($stream);
    }
}
