<?php

namespace App\Services;

use Exception;
use phpseclib3\Net\SSH2;

class MikrotikSSHService
{
    protected SSH2 $ssh;

    public function __construct(string $host, int $port, string $username, string $password, int $timeout = 5)
    {
        $this->ssh = new SSH2($host, $port, $timeout);

        // Append "+ct" to disable console colors and terminal configurations if not already present
        $sshUser = str_ends_with($username, '+ct') ? $username : $username . '+ct';

        if (! $this->ssh->login($sshUser, $password)) {
            // Fallback to login without "+ct" if it fails
            if (! $this->ssh->login($username, $password)) {
                throw new Exception("SSH login failed for {$host}");
            }
        }
    }

    /**
     * Check whether the underlying SSH2 connection is still open and authenticated.
     */
    public function isConnected(): bool
    {
        return $this->ssh->isConnected() && $this->ssh->isAuthenticated();
    }

    /**
     * Execute a raw SSH command and return the raw output string.
     *
     * @throws \RuntimeException on transport failure
     */
    public function executeCommand(string $command): string
    {
        return (string) $this->ssh->exec($command);
    }

    /**
     * Execute a RouterOS command that requires an interactive PTY session.
     *
     * Some RouterOS commands (notably /system backup save) are silently ignored
     * when sent via SSH exec without a pseudo-terminal. This method allocates a
     * PTY, waits for the interactive shell prompt (consuming the login banner),
     * sends the command, waits for the router to finish, then reads the response.
     *
     * @throws Exception on SSH failure
     */
    public function executePtyCommand(string $command, int $waitSeconds = 5): string
    {
        $this->ssh->enablePTY();

        // Wait for the RouterOS prompt, consuming the full login banner.
        // Without a regex here, banner log lines bleed into the command output.
        $this->ssh->read('/\[.+\@.+\]\s*>/');

        // Send the command
        $this->ssh->write($command."\n");

        // Give RouterOS time to execute (e.g. write backup file to flash)
        sleep($waitSeconds);

        // Read until the next RouterOS prompt — this is the command's own output
        $output = $this->ssh->read('/\[.+\@.+\]\s*>/');

        $this->ssh->write("/quit\n");

        return $output ?? '';
    }

    /**
     * Execute a RouterOS SSH command and return normalized parsed rows.
     *
     * @throws \RuntimeException when RouterOS returns a CLI error message
     */
    public function executeCommandParsable(string $command): array
    {
        $output = trim((string) $this->ssh->exec($command));

        if (empty($output)) {
            return [];
        }

        // Clean ANSI escape sequences
        $output = preg_replace('/[\x1b\x9b][[()#;?]*(?:[0-9]{1,4}(?:;[0-9]{0,4})*)?[0-9A-ORZcf-nqry=><]/', '', $output);
        $output = trim($output);

        if (empty($output)) {
            return [];
        }

        if ($this->isCliErrorOutput($output)) {
            throw new \RuntimeException('MikroTik SSH Error: '.$output);
        }

        if ($this->isTerseFormat($output)) {
            return $this->parseTerseFormat($output);
        }

        if ($this->isColonFormat($output)) {
            return $this->parseColonFormat($output);
        }

        return $this->parseListFormat($output);
    }

    /**
     * Detect RouterOS CLI error outputs so callers (e.g. RouterOS v6 retries) can react cleanly.
     */
    protected function isCliErrorOutput(string $output): bool
    {
        // Multi-line data output in terse or colon format is valid data unless it is strictly an error message
        if ($this->isTerseFormat($output) || $this->isColonFormat($output)) {
            return false;
        }

        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $output))));
        foreach ($lines as $rawLine) {
            $lowerLine = strtolower($rawLine);
            foreach ([
                'syntax error',
                'bad command name',
                'expected end of command',
                'no such item',
                'failure:',
                'input does not match',
                'ambiguous argument',
                'not enough permissions',
                'script error:',
            ] as $prefix) {
                if (str_starts_with($lowerLine, $prefix)) {
                    return true;
                }
            }

            if (preg_match('/(?:syntax error|expected end of command|bad command name)\s*\(line\s+\d+/i', $lowerLine)) {
                return true;
            }
        }

        return false;
    }

    // ─── Format Detectors ─────────────────────────────────────────────────────

    protected function isColonFormat(string $output): bool
    {
        foreach (preg_split('/\r\n|\r|\n/', $output) as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || preg_match('/^(?:Flags|Columns|failure|error):/i', $line)) {
                continue;
            }
            if (preg_match('/^[a-zA-Z][a-zA-Z0-9\-]*:\s*.+$/', $line)) {
                return true;
            }
        }

        return false;
    }

    protected function isTerseFormat(string $output): bool
    {
        return (bool) preg_match('/^\s*\d+\s+.*[^\s]=[^\s].*$/m', $output);
    }

    // ─── Format Parsers ───────────────────────────────────────────────────────

    /**
     * Normalize parsed values to match the API data types and units.
     */
    protected function normalizeValue(string $key, string $value): mixed
    {
        $value = trim($value);

        // Normalize memory and hdd size keys to bytes
        $sizeKeys = [
            'free-memory', 'total-memory', 'free-hdd-space', 'total-hdd-space',
            'memory-size', 'hdd-size', 'active-flow-bytes', 'inactive-flow-bytes',
        ];
        if (in_array($key, $sizeKeys, true)) {
            if (preg_match('/^([\d\.]+)\s*(?:(GiB|MiB|KiB|B|GB|MB|KB)|(g|m|k))?$/i', $value, $matches)) {
                $number = (float) $matches[1];
                $unit = strtolower($matches[2] ?? $matches[3] ?? '');

                switch ($unit) {
                    case 'gib':
                    case 'gb':
                    case 'g':
                        return (int) ($number * 1024 * 1024 * 1024);
                    case 'mib':
                    case 'mb':
                    case 'm':
                        return (int) ($number * 1024 * 1024);
                    case 'kib':
                    case 'kb':
                    case 'k':
                        return (int) ($number * 1024);
                    case 'b':
                    default:
                        return (int) $number;
                }
            }
        }

        // Normalize CPU frequency
        if ($key === 'cpu-frequency') {
            if (preg_match('/^(\d+)\s*(?:MHz)?$/i', $value, $matches)) {
                return (int) $matches[1];
            }
        }

        // Normalize CPU load and bad-blocks percentage
        if ($key === 'cpu-load' || $key === 'bad-blocks') {
            if (preg_match('/^([\d\.]+)\s*%?$/', $value, $matches)) {
                return str_contains($matches[1], '.') ? (float) $matches[1] : (int) $matches[1];
            }
        }

        // Normalize CPU count and other integer fields
        if ($key === 'cpu-count' || $key === 'write-sect-since-reboot' || $key === 'write-sect-total') {
            if (ctype_digit($value)) {
                return (int) $value;
            }
        }

        // Normalize temperature (e.g. 35C -> 35) and voltage (e.g. 12.1V -> 12.1)
        if ($key === 'temperature') {
            if (preg_match('/^([\d\.]+)\s*C?$/i', $value, $matches)) {
                return str_contains($matches[1], '.') ? (float) $matches[1] : (int) $matches[1];
            }
        }
        if ($key === 'voltage') {
            if (preg_match('/^([\d\.]+)\s*V?$/i', $value, $matches)) {
                return str_contains($matches[1], '.') ? (float) $matches[1] : (int) $matches[1];
            }
        }

        return $value;
    }

    protected function parseColonFormat(string $output): array
    {
        $data = [];
        foreach (explode("\n", $output) as $line) {
            if (str_contains($line, ':')) {
                [$key, $value] = array_map('trim', explode(':', $line, 2));
                $data[$key] = $this->normalizeValue($key, $value);
            }
        }

        return [$data];
    }

    protected function parseTerseFormat(string $output): array
    {
        $entries = [];
        $currentIndex = null;

        foreach (preg_split('/\r\n|\r|\n/', trim($output)) as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || preg_match('/^(?:Flags|Columns):/i', $line)) {
                continue;
            }

            if (preg_match('/^(\d+)\s+([A-Z*\s]*?)(?=;;;|\S+=|$)/', $line, $m)) {
                $index = $m[1];
                $flags = preg_replace('/\s+/', '', $m[2] ?? '');
                $isDisabled = str_contains($flags, 'X');

                $entry = [
                    'id' => $index,
                    '.id' => $index,
                    'disabled' => $isDisabled ? 'true' : 'false',
                    'status' => $isDisabled ? 'disable' : 'active',
                ];

                $entries[] = $entry;
                $currentIndex = count($entries) - 1;
            } elseif ($currentIndex === null) {
                continue;
            }

            // Parse key=value attributes (supporting RouterOS backslash-escaped quotes inside quoted strings)
            preg_match_all('/([^\s=]+)=("(?:[^"\\\\]|\\\\.)*"|[^\s"]+)/', $line, $matches, PREG_SET_ORDER);
            foreach ($matches as $kv) {
                $key = $kv[1];
                $rawVal = $kv[2];
                if (strlen($rawVal) >= 2 && str_starts_with($rawVal, '"') && str_ends_with($rawVal, '"')) {
                    $value = str_replace(['\\"', '\\\\'], ['"', '\\'], substr($rawVal, 1, -1));
                } else {
                    $value = $rawVal;
                }
                $entries[$currentIndex][$key] = $this->normalizeValue($key, $value);
            }
        }

        return $entries;
    }

    protected function parseListFormat(string $output): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $output))));
    }
}
