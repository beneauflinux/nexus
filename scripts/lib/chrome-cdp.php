<?php
declare(strict_types=1);

/**
 * Minimaler Chrome-DevTools-Protocol-Client über WebSocket.
 *
 * Nur für die Smoke-Tests gedacht: Textframes, JSON-Nachrichten und
 * Input.dispatchTouchEvent. Kein vollständiger CDP-Client; Events werden
 * ignoriert, weil die Testseite ihren Zustand per Runtime.evaluate liefert.
 */
final class ChromeCdp
{
    /** @var resource|null */
    private $socket = null;
    /** Bytes, die im selben TCP-Chunk nach dem HTTP-Handshake ankamen. */
    private string $pending = '';
    private int $nextId = 0;

    public function __construct(string $webSocketUrl, float $timeoutSeconds = 10.0)
    {
        $parts = parse_url($webSocketUrl);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'ws') {
            throw new RuntimeException('Ungültige CDP-WebSocket-URL.');
        }

        $host = (string)($parts['host'] ?? '127.0.0.1');
        $port = (int)($parts['port'] ?? 80);
        $path = (string)($parts['path'] ?? '/');
        if (isset($parts['query'])) $path .= '?' . $parts['query'];

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 10);
        if (!is_resource($socket)) {
            throw new RuntimeException('CDP-Verbindung fehlgeschlagen: ' . $errstr);
        }
        self::applyTimeout($socket, $timeoutSeconds);
        $this->socket = $socket;

        $key = base64_encode(random_bytes(16));
        $request = "GET {$path} HTTP/1.1\r\n"
            . "Host: {$host}:{$port}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";
        fwrite($socket, $request);

        $response = '';
        $headerEnd = false;
        while ($headerEnd === false) {
            $chunk = fread($socket, 1024);
            if ($chunk === false || $chunk === '') break;
            $response .= $chunk;
            $headerEnd = strpos($response, "\r\n\r\n");
            if ($headerEnd === false && strlen($response) > 16384) break;
        }
        if ($headerEnd === false || !preg_match('~^HTTP/1\.1 101~', $response)) {
            fclose($socket);
            $this->socket = null;
            throw new RuntimeException('CDP-WebSocket-Handshake fehlgeschlagen.');
        }
        // Chrome kann bereits gesendete Frames an die HTTP-Header anhängen.
        $this->pending = substr($response, $headerEnd + 4);
    }

    public function __destruct()
    {
        $this->close();
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            try { $this->sendFrame('', 0x8); } catch (Throwable $e) { /* best effort */ }
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    /** Setzt das Zeitlimit für die nächsten CDP-Antworten (Sekunden, auch Bruchteile). */
    public function setTimeout(float $seconds): void
    {
        if (!is_resource($this->socket)) return;
        self::applyTimeout($this->socket, $seconds);
    }

    /** @param resource $socket */
    private static function applyTimeout($socket, float $seconds): void
    {
        $seconds = max(0.05, $seconds);
        $whole = (int)floor($seconds);
        $micro = min(999999, (int)(($seconds - $whole) * 1000000));
        stream_set_timeout($socket, $whole, $micro);
    }

    /**
     * Sendet eine CDP-Methode und wartet auf die passende Antwort-ID.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public function call(string $method, array $params = []): array
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('CDP ist nicht verbunden.');
        }

        $id = ++$this->nextId;
        $payload = json_encode([
            'id' => $id,
            'method' => $method,
            'params' => (object)$params,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw new RuntimeException('CDP-Nachricht konnte nicht kodiert werden.');
        }
        $this->sendFrame($payload, 0x1);

        $fragments = '';
        while (true) {
            [$fin, $opcode, $data] = $this->readFrame();
            if ($opcode === 0x9) {
                $this->sendFrame($data, 0xA); // Ping → Pong
                continue;
            }
            if ($opcode === 0x8) {
                throw new RuntimeException('CDP-WebSocket wurde geschlossen.');
            }
            if ($opcode === 0x1 || $opcode === 0x2) {
                $fragments = $data;
                if (!$fin) continue;
            } elseif ($opcode === 0x0) {
                $fragments .= $data;
                if (!$fin) continue;
            } else {
                continue;
            }

            $message = json_decode($fragments, true);
            $fragments = '';
            if (!is_array($message)) continue;
            if (isset($message['id']) && (int)$message['id'] === $id) {
                if (isset($message['error'])) {
                    $error = $message['error'];
                    throw new RuntimeException('CDP-Fehler: ' . (string)($error['message'] ?? 'unbekannt'));
                }
                $result = $message['result'] ?? [];
                return is_array($result) ? $result : [];
            }
            // Events ignorieren; die Testseite wird per Runtime.evaluate gepollt.
        }
    }

    /** Wertet einen synchronen JavaScript-Ausdruck aus. */
    public function evaluate(string $expression)
    {
        $result = $this->call('Runtime.evaluate', [
            'expression' => $expression,
            'returnByValue' => true,
        ]);
        if (isset($result['exceptionDetails'])) {
            $details = $result['exceptionDetails'];
            $text = $details['exception']['description'] ?? $details['text'] ?? 'unbekannt';
            throw new RuntimeException('JavaScript-Fehler: ' . (string)$text);
        }
        return $result['result']['value'] ?? null;
    }

    /** @param list<array{x:float|int,y:float|int,id?:int}> $points */
    public function touch(string $type, array $points): void
    {
        $this->call('Input.dispatchTouchEvent', [
            'type' => $type,
            'touchPoints' => $points,
        ]);
    }

    /** Navigiert und wartet, bis die Zielseite vollständig geladen ist. */
    public function navigate(string $url, string $expectedPath): void
    {
        $this->call('Page.navigate', ['url' => $url]);
        $deadline = microtime(true) + 15;
        $seen = false;

        while (microtime(true) < $deadline) {
            try {
                $href = $this->evaluate('String(location.href)');
                if (is_string($href) && str_contains($href, $expectedPath)) {
                    $seen = true;
                    if ($this->evaluate('document.readyState') === 'complete') return;
                }
            } catch (Throwable $e) {
                // Der Ausführungskontext wechselt während der Navigation.
            }
            usleep(100000);
        }

        throw new RuntimeException($seen
            ? 'Seite wurde nicht fertig geladen.'
            : 'Navigation nicht angekommen.');
    }

    private function sendFrame(string $payload, int $opcode): void
    {
        if (!is_resource($this->socket)) return;

        $length = strlen($payload);
        $header = chr(0x80 | ($opcode & 0x0f));
        if ($length < 126) {
            $header .= chr(0x80 | $length);
        } elseif ($length <= 0xFFFF) {
            $header .= chr(0x80 | 126) . pack('n', $length);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $length);
        }

        $mask = random_bytes(4);
        $masked = '';
        for ($i = 0; $i < $length; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }
        @fwrite($this->socket, $header . $mask . $masked);
    }

    /** @return array{0:bool,1:int,2:string} */
    private function readFrame(): array
    {
        $header = $this->readBytes(2);
        $b1 = ord($header[0]);
        $b2 = ord($header[1]);
        $fin = ($b1 & 0x80) !== 0;
        $opcode = $b1 & 0x0f;
        $masked = ($b2 & 0x80) !== 0;
        $length = $b2 & 0x7f;

        if ($length === 126) {
            $length = unpack('n', $this->readBytes(2))[1];
        } elseif ($length === 127) {
            $length = unpack('J', $this->readBytes(8))[1];
        }

        $mask = $masked ? $this->readBytes(4) : '';
        $payload = $length > 0 ? $this->readBytes($length) : '';
        if ($masked) {
            for ($i = 0; $i < $length; $i++) {
                $payload[$i] = $payload[$i] ^ $mask[$i % 4];
            }
        }
        return [$fin, $opcode, $payload];
    }

    private function readBytes(int $length): string
    {
        $data = '';
        if ($this->pending !== '') {
            $data = substr($this->pending, 0, $length);
            $this->pending = substr($this->pending, $length);
        }
        while (strlen($data) < $length) {
            if (!is_resource($this->socket)) {
                throw new RuntimeException('CDP-Verbindung geschlossen.');
            }
            $chunk = fread($this->socket, $length - strlen($data));
            if ($chunk === false) {
                throw new RuntimeException('CDP-Lesen fehlgeschlagen.');
            }
            if ($chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                if (!empty($meta['timed_out'])) {
                    throw new RuntimeException('CDP-Timeout.');
                }
                if (feof($this->socket)) {
                    throw new RuntimeException('CDP-Verbindung beendet.');
                }
                usleep(1000);
                continue;
            }
            $data .= $chunk;
        }
        return $data;
    }
}
