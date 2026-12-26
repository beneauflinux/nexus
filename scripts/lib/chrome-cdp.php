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
    /** Gelesene, noch nicht verbrauchte Bytes (Handshake-Rest oder Teilframe). */
    private string $pending = '';
    /** Text einer begonnenen, noch nicht abgeschlossenen Nachricht. */
    private string $fragments = '';
    private int $nextId = 0;
    /** Zeitlimit einer CDP-Anfrage in Sekunden. */
    private float $timeoutSeconds = 30.0;
    /** Absolute Deadline der laufenden Anfrage (0 = noch keine gesetzt). */
    private float $deadline = 0.0;
    /** Methode der laufenden Anfrage (für Timeout-Meldungen). */
    private string $method = '';

    public function __construct(string $webSocketUrl, float $timeoutSeconds = 30.0)
    {
        $parts = parse_url($webSocketUrl);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'ws') {
            throw new RuntimeException('Ungültige CDP-WebSocket-URL.');
        }

        $this->timeoutSeconds = max(0.05, $timeoutSeconds);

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
        self::applyTimeout($socket, $this->timeoutSeconds);
        $this->socket = $socket;

        $key = base64_encode(random_bytes(16));
        $request = "GET {$path} HTTP/1.1\r\n"
            . "Host: {$host}:{$port}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";
        $offset = 0;
        $requestLength = strlen($request);
        while ($offset < $requestLength) {
            $written = @fwrite($socket, substr($request, $offset));
            if ($written === false || $written === 0) break;
            $offset += $written;
        }

        $this->deadline = microtime(true) + $this->timeoutSeconds;
        $headerEnd = false;
        try {
            while (($headerEnd = strpos($this->pending, "\r\n\r\n")) === false) {
                if (strlen($this->pending) > 16384) break;
                $this->fillPending();
            }
        } catch (Throwable $e) {
            $headerEnd = false;
        }
        $head = $headerEnd !== false ? substr($this->pending, 0, $headerEnd + 4) : '';
        if ($headerEnd === false || !preg_match('~^HTTP/1\.1 101~', $head)) {
            @fclose($socket);
            $this->socket = null;
            throw new RuntimeException('CDP-WebSocket-Handshake fehlgeschlagen.');
        }
        // Chrome kann bereits gesendete Frames an die HTTP-Header anhängen.
        $this->pending = substr($this->pending, $headerEnd + 4);
        $this->deadline = 0.0;
    }

    public function __destruct()
    {
        $this->close();
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            self::applyTimeout($this->socket, 1.0);
            try { $this->sendFrame('', 0x8); } catch (Throwable $e) { /* best effort */ }
            @fclose($this->socket);
        }
        $this->socket = null;
        $this->pending = '';
        $this->fragments = '';
        $this->deadline = 0.0;
        $this->method = '';
    }

    /** Setzt das Zeitlimit für die nächsten CDP-Antworten (Sekunden, auch Bruchteile). */
    public function setTimeout(float $seconds): void
    {
        $this->timeoutSeconds = max(0.05, $seconds);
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
        // Eine Anfrage bekommt ein gemeinsames Zeitlimit. Ein Timeout lässt
        // angefangene Frames im Puffer, damit die nächste Anfrage synchron bleibt.
        $this->method = $method;
        $this->deadline = microtime(true) + $this->timeoutSeconds;
        $this->sendFrame($payload, 0x1);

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
                $this->fragments = $data;
                if (!$fin) continue;
            } elseif ($opcode === 0x0) {
                $this->fragments .= $data;
                if (!$fin) continue;
            } else {
                continue;
            }

            $message = json_decode($this->fragments, true);
            $this->fragments = '';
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
        $frame = $header . $mask . self::applyMask($payload, $mask);
        $total = strlen($frame);
        $offset = 0;
        while ($offset < $total) {
            $written = @fwrite($this->socket, substr($frame, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('CDP-Senden fehlgeschlagen.');
            }
            $offset += $written;
        }
    }

    /** @return array{0:bool,1:int,2:string} */
    private function readFrame(): array
    {
        $this->ensureBytes(2);
        $b1 = ord($this->pending[0]);
        $b2 = ord($this->pending[1]);
        $fin = ($b1 & 0x80) !== 0;
        $opcode = $b1 & 0x0f;
        $masked = ($b2 & 0x80) !== 0;
        $length = $b2 & 0x7f;
        $offset = 2;

        if ($length === 126) {
            $this->ensureBytes($offset + 2);
            $length = unpack('n', substr($this->pending, $offset, 2))[1];
            $offset += 2;
        } elseif ($length === 127) {
            $this->ensureBytes($offset + 8);
            $length = unpack('J', substr($this->pending, $offset, 8))[1];
            $offset += 8;
        }
        if ($length < 0 || $length > 268435456) {
            throw new RuntimeException('CDP-Frame ungültig.');
        }

        $mask = '';
        if ($masked) {
            $this->ensureBytes($offset + 4);
            $mask = substr($this->pending, $offset, 4);
            $offset += 4;
        }

        $this->ensureBytes($offset + $length);
        $payload = $length > 0 ? substr($this->pending, $offset, $length) : '';
        $this->pending = substr($this->pending, $offset + $length);
        if ($masked && $length > 0) {
            $payload = self::applyMask($payload, $mask);
        }
        return [$fin, $opcode, $payload];
    }

    /** WebSocket-Maske (Client→Server und Server→Client) auf Nutzdaten anwenden. */
    private static function applyMask(string $payload, string $mask): string
    {
        $length = strlen($payload);
        if ($length === 0) return '';
        $key = substr(str_repeat($mask, intdiv($length + 3, 4)), 0, $length);
        return $payload ^ $key;
    }

    /** Wartet, bis mindestens $length Bytes im Puffer liegen. */
    private function ensureBytes(int $length): void
    {
        while (strlen($this->pending) < $length) {
            $this->fillPending();
        }
    }

    /**
     * Liest den nächsten verfügbaren Block in den Puffer.
     *
     * Unter Windows liefert fread() bei Zeitüberschreitung false statt ''.
     * Maßgeblich ist deshalb stream_get_meta_data(): Ein Timeout ist nur dann
     * ein Fehler, wenn die Deadline der Anfrage abgelaufen ist. Bis dahin
     * bleiben bereits gelesene Bytes im Puffer und der Frame wird später
     * vollständig zusammengesetzt.
     */
    private function fillPending(): void
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('CDP-Verbindung geschlossen.');
        }
        while (true) {
            $remaining = $this->deadline - microtime(true);
            if ($remaining <= 0.0) {
                $seconds = rtrim(rtrim(number_format($this->timeoutSeconds, 1, '.', ''), '0'), '.');
                $context = $this->method !== '' ? $this->method : 'Handshake';
                throw new RuntimeException('CDP-Timeout (' . $context . ', ' . $seconds . ' s).');
            }
            // Kurze Lesescheiben, damit Teilframes und Deadline sicher bleiben.
            self::applyTimeout($this->socket, min($remaining, 1.0));
            $chunk = @fread($this->socket, 65536);
            if (is_string($chunk) && $chunk !== '') {
                $this->pending .= $chunk;
                return;
            }
            $meta = stream_get_meta_data($this->socket);
            if (!empty($meta['timed_out'])) {
                usleep(1000);
                continue;
            }
            if (!empty($meta['eof']) || feof($this->socket)) {
                throw new RuntimeException('CDP-Verbindung beendet.');
            }
            if ($chunk === false) {
                throw new RuntimeException('CDP-Lesen fehlgeschlagen.');
            }
            usleep(1000);
        }
    }
}
