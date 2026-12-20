<?php
declare(strict_types=1);

namespace Kidonest\Auth;

use RuntimeException;

final class ConsoleInput
{
    public static function readLine(string $prompt): string
    {
        fwrite(STDOUT, $prompt . ': ');
        $line = fgets(STDIN);
        if ($line === false) {
            throw new RuntimeException('Console input is unavailable.');
        }

        return rtrim($line, "\r\n");
    }

    public static function readHidden(string $prompt): string
    {
        return PHP_OS_FAMILY === 'Windows'
            ? self::readHiddenWindows($prompt)
            : self::readHiddenUnix($prompt);
    }

    public static function clear(string &$value): void
    {
        if ($value === '') {
            return;
        }

        if (function_exists('sodium_memzero')) {
            sodium_memzero($value);
            return;
        }

        $value = str_repeat("\0", strlen($value));
        $value = '';
    }

    private static function readHiddenWindows(string $prompt): string
    {
        $escapedPrompt = str_replace(
            ['`', '"', '$'],
            ['``', '`"', '`$'],
            $prompt
        );
        $script = '$secure = Read-Host -AsSecureString -Prompt "'
            . $escapedPrompt
            . '"; $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure); '
            . 'try { $plain = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer); '
            . '[Console]::Out.Write([Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($plain))) } '
            . 'finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer); $secure.Dispose() }';

        $process = proc_open(
            ['powershell.exe', '-NoProfile', '-Command', $script],
            [
                0 => STDIN,
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Secure console input is unavailable.');
        }

        $encoded = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0 || !is_string($encoded)) {
            throw new RuntimeException('Secure console input failed.');
        }

        $password = base64_decode(trim($encoded), true);
        if (!is_string($password)) {
            throw new RuntimeException('Secure console input failed.');
        }

        return $password;
    }

    private static function readHiddenUnix(string $prompt): string
    {
        $terminalState = shell_exec('stty -g 2>/dev/null');
        if (!is_string($terminalState) || trim($terminalState) === '') {
            throw new RuntimeException('A terminal is required for password input.');
        }

        $terminalState = trim($terminalState);
        shell_exec('stty -echo');
        try {
            fwrite(STDOUT, $prompt . ': ');
            $line = fgets(STDIN);
            if ($line === false) {
                throw new RuntimeException('Console input is unavailable.');
            }

            return rtrim($line, "\r\n");
        } finally {
            shell_exec('stty ' . escapeshellarg($terminalState));
            fwrite(STDOUT, PHP_EOL);
        }
    }
}
