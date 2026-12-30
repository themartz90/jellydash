<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

final class ArrHttpClient implements ArrTransport
{
    private const MAX_HEADER_BYTES = 32768;

    public function request(ArrHttpRequest $request): ArrHttpResponse
    {
        $this->validateUrl($request->url);

        $handle = curl_init();
        if (!$handle instanceof \CurlHandle) {
            throw new ArrApiException(ArrApiException::REASON_UNREACHABLE);
        }

        $body = '';
        /** @var array<string, list<string>> $headers */
        $headers = [];
        $headerBytes = 0;
        $overflow = false;
        $maxBytes = max(1024, $request->maxResponseBytes);

        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $request->headers,
            CURLOPT_CONNECTTIMEOUT_MS => min(2500, max(500, $request->timeoutMs)),
            CURLOPT_TIMEOUT_MS => max(500, $request->timeoutMs),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => $request->verifyTls,
            CURLOPT_SSL_VERIFYHOST => $request->verifyTls ? 2 : 0,
            CURLOPT_PROXY => '',
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $ch, string $line) use (&$headers, &$headerBytes, &$overflow): int {
                $len = strlen($line);
                $headerBytes += $len;
                if ($headerBytes > self::MAX_HEADER_BYTES) {
                    $overflow = true;
                    return 0;
                }
                $trimmed = trim($line);
                if (str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $key = strtolower(trim($name));
                    $headers[$key][] = trim($value);
                }

                return $len;
            },
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $ch, string $chunk) use (&$body, &$overflow, $maxBytes): int {
                $len = strlen($chunk);
                if (strlen($body) + $len > $maxBytes) {
                    $overflow = true;
                    return 0;
                }
                $body .= $chunk;

                return $len;
            },
        ];

        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        }

        curl_setopt_array($handle, $options);

        try {
            $ok = curl_exec($handle);
            $errno = curl_errno($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($handle);
        }

        if ($overflow) {
            throw new ArrApiException(ArrApiException::REASON_RESPONSE_TOO_LARGE);
        }
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw new ArrApiException(ArrApiException::REASON_TIMEOUT);
        }
        if ($ok === false || $errno !== CURLE_OK) {
            throw new ArrApiException(ArrApiException::REASON_UNREACHABLE);
        }

        return new ArrHttpResponse($status, $body, $headers);
    }

    private function validateUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new ArrApiException(ArrApiException::REASON_INVALID_URL);
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new ArrApiException(ArrApiException::REASON_INVALID_URL);
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ArrApiException(ArrApiException::REASON_INVALID_URL);
        }
    }
}
