<?php

// SPDX-License-Identifier: GPL-2.0-only

declare(strict_types=1);

/**
 * Minimal self-contained MikroTik RouterOS v7 binary API client (api / api-ssl).
 */
final class RouterOsApiClient
{
    /** @var array<string, self> */
    private static $pool = [];

    /** @var resource|null */
    private $socket = null;
    private $host;
    private $port;
    private $username;
    private $password;
    private $useTls;
    private $verifyTls;
    private $timeout;

    public function __construct(
        string $host,
        int $port,
        string $username,
        string $password,
        bool $useTls = false,
        bool $verifyTls = true,
        int $timeout = 60
    ) {
        $this->host = $host;
        $this->port = $port;
        $this->username = $username;
        $this->password = $password;
        $this->useTls = $useTls;
        $this->verifyTls = $verifyTls;
        $this->timeout = max(5, min(300, $timeout));
    }

    public static function forRouter(array $router, int $timeout = 60): self
    {
        $protocol = (string) ($router['protocol'] ?? 'api');
        $useTls = $protocol === 'api_ssl';
        $host = (string) ($router['host'] ?? '');
        $port = (int) ($router['port'] ?? ($useTls ? 8729 : 8728));
        $username = trim((string) ($router['username'] ?? ''));
        $password = (string) ($router['password'] ?? '');
        $verifyTls = !empty($router['verifyTls']);
        $key = implode('|', [$protocol, $host, $port, $username, $verifyTls ? '1' : '0', hash('sha256', $password)]);

        if (!isset(self::$pool[$key])) {
            self::$pool[$key] = new self($host, $port, $username, $password, $useTls, $verifyTls, $timeout);
        }
        return self::$pool[$key];
    }

    public static function closeAll(): void
    {
        foreach (self::$pool as $client) {
            $client->close();
        }
        self::$pool = [];
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    public function connect(): void
    {
        if (is_resource($this->socket) && !feof($this->socket)) {
            return;
        }
        $this->close();
        $socketHost = filter_var($this->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            ? '[' . $this->host . ']'
            : $this->host;
        $scheme = $this->useTls ? 'tls://' : 'tcp://';
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => $this->verifyTls,
                'verify_peer_name' => $this->verifyTls,
                'allow_self_signed' => !$this->verifyTls,
            ],
        ]);
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $scheme . $socketHost . ':' . $this->port,
            $errno,
            $errstr,
            min(10, $this->timeout),
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!$socket) {
            throw new RuntimeException('RouterOS API connection failed (' . ($errstr ?: 'network error #' . $errno) . ')');
        }
        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;
        try {
            $this->login();
        } catch (RuntimeException $e) {
            // Dropped before answering the login: RouterOS refusing this client (available-from, max-sessions) or a TLS port, not bad credentials.
            if ($e->getMessage() !== 'RouterOS API connection closed unexpectedly') throw $e;
            $this->close();
            throw new RuntimeException('RouterOS API closed the connection during login');
        }
    }

    private function login(): void
    {
        $response = $this->sendRaw(['/login', '=name=' . $this->username, '=password=' . $this->password]);
        foreach ($response as $sentence) {
            $type = $sentence['_type'] ?? '';
            if ($type === '!trap' || $type === '!fatal') {
                $this->close();
                throw new RuntimeException('RouterOS API login failed: ' . ($sentence['message'] ?? 'invalid credentials'));
            }
            if ($type === '!done' && isset($sentence['ret']) && preg_match('/^[0-9a-fA-F]+$/', (string) $sentence['ret'])) {
                $challenge = @hex2bin((string) $sentence['ret']);
                if ($challenge === false) {
                    $this->close();
                    throw new RuntimeException('RouterOS API login failed: invalid challenge');
                }
                $legacy = $this->sendRaw([
                    '/login',
                    '=name=' . $this->username,
                    '=response=00' . md5("\x00" . $this->password . $challenge),
                ]);
                foreach ($legacy as $ls) {
                    if (($ls['_type'] ?? '') === '!trap' || ($ls['_type'] ?? '') === '!fatal') {
                        $this->close();
                        throw new RuntimeException('RouterOS API login failed: ' . ($ls['message'] ?? 'invalid credentials'));
                    }
                }
            }
        }
    }

    public function command(string $command, array $params = []): array
    {
        $words = ['/' . ltrim($command, '/')];
        foreach ($params as $key => $value) {
            if ($value === null) continue;
            if (is_bool($value)) {
                $strVal = $value ? 'yes' : 'no';
            } else {
                $strVal = (string) $value;
            }
            if (isset($key[0]) && $key[0] === '?') {
                $words[] = $key . '=' . $strVal;
            } else {
                $words[] = '=' . $key . '=' . $strVal;
            }
        }
        $wasConnected = is_resource($this->socket);
        try {
            $this->connect();
            $sentences = $this->sendRaw($words);
        } catch (RuntimeException $e) {
            if (!$wasConnected) {
                throw $e;
            }
            // Retry once if a previously pooled socket dropped.
            $this->close();
            $this->connect();
            $sentences = $this->sendRaw($words);
        }

        $rows = [];
        foreach ($sentences as $sentence) {
            $type = $sentence['_type'] ?? '';
            if ($type === '!trap' || $type === '!fatal') {
                $msg = $sentence['message'] ?? 'command failed';
                if ($type === '!fatal') $this->close();
                throw new RuntimeException('RouterOS API ' . $words[0] . ': ' . $msg);
            }
            if ($type === '!re') {
                unset($sentence['_type']);
                $rows[] = $sentence;
            }
        }
        return $rows;
    }

    /**
     * Encode a RouterOS API word with standard variable-length prefix.
     */
    public static function encodeWord(string $word): string
    {
        $len = strlen($word);
        if ($len < 0x80) {
            $prefix = chr($len);
        } elseif ($len < 0x4000) {
            $prefix = pack('n', $len | 0x8000);
        } elseif ($len < 0x200000) {
            $prefix = chr(($len >> 16) | 0xC0) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        } elseif ($len < 0x10000000) {
            $prefix = pack('N', $len | 0xE0000000);
        } else {
            $prefix = chr(0xF0) . pack('N', $len);
        }
        return $prefix . $word;
    }

    private function sendRaw(array $words): array
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('RouterOS API socket is not connected');
        }
        $payload = '';
        foreach ($words as $word) {
            $payload .= self::encodeWord((string) $word);
        }
        $payload .= "\x00";
        $this->writeAll($payload);

        $sentences = [];
        while (true) {
            $sentence = $this->readSentence();
            if (!$sentence) {
                continue;
            }
            $sentences[] = $sentence;
            $type = $sentence['_type'] ?? '';
            if ($type === '!done' || $type === '!fatal') {
                return $sentences;
            }
        }
    }

    private function writeAll(string $data): void
    {
        $total = strlen($data);
        $written = 0;
        while ($written < $total) {
            $n = @fwrite($this->socket, substr($data, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Failed writing to RouterOS API socket');
            }
            $written += $n;
        }
    }

    private function readBytes(int $length): string
    {
        if ($length === 0) return '';
        $buf = '';
        while (strlen($buf) < $length) {
            $chunk = @fread($this->socket, $length - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                if (!empty($meta['timed_out'])) {
                    throw new RuntimeException('RouterOS API read timed out');
                }
                throw new RuntimeException('RouterOS API connection closed unexpectedly');
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private function readWord(): string
    {
        $b0 = ord($this->readBytes(1));
        if (($b0 & 0x80) === 0x00) {
            $len = $b0;
        } elseif (($b0 & 0xC0) === 0x80) {
            $b1 = ord($this->readBytes(1));
            $len = (($b0 & 0x3F) << 8) + $b1;
        } elseif (($b0 & 0xE0) === 0xC0) {
            $bytes = $this->readBytes(2);
            $len = (($b0 & 0x1F) << 16) + (ord($bytes[0]) << 8) + ord($bytes[1]);
        } elseif (($b0 & 0xF0) === 0xE0) {
            $bytes = $this->readBytes(3);
            $len = (($b0 & 0x0F) << 24) + (ord($bytes[0]) << 16) + (ord($bytes[1]) << 8) + ord($bytes[2]);
        } elseif (($b0 & 0xF8) === 0xF0) {
            $unpacked = unpack('Nlen', $this->readBytes(4));
            $len = (int) $unpacked['len'];
        } else {
            throw new RuntimeException('Invalid RouterOS API word length byte');
        }
        return $this->readBytes($len);
    }

    private function readSentence(): array
    {
        $sentence = [];
        while (true) {
            $word = $this->readWord();
            if ($word === '') {
                return $sentence;
            }
            if (!isset($sentence['_type']) && isset($word[0]) && $word[0] === '!') {
                $sentence['_type'] = $word;
                continue;
            }
            if (isset($word[0]) && $word[0] === '=') {
                $rest = substr($word, 1);
                $eq = strpos($rest, '=');
                if ($eq !== false) {
                    $key = substr($rest, 0, $eq);
                    $val = substr($rest, $eq + 1);
                    $sentence[$key] = $val;
                }
            }
        }
    }
}

register_shutdown_function([RouterOsApiClient::class, 'closeAll']);
