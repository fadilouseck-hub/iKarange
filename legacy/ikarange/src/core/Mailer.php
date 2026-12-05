<?php

/**
 * Outgoing e-mail (no Composer on this site). Multipart HTML + text, optional PDF attachments.
 *
 * Transport from the environment:
 *  - MAIL_TRANSPORT=log  (default) — the message is written to storage/mail/*.eml, nothing is sent;
 *  - MAIL_TRANSPORT=mail — PHP mail() (OVH shared hosting).
 * MAIL_FROM / MAIL_FROM_NAME set the sender. Callers log every attempt (see SubscriptionNotifier → sub_mail_log).
 */
final class Mailer
{
    private string $transport;

    public function __construct(?string $transport = null, private ?string $root = null)
    {
        $transport = strtolower(trim((string)($transport ?? getenv('MAIL_TRANSPORT') ?: 'log')));
        $this->transport = $transport === 'mail' ? 'mail' : 'log';
        $this->root ??= dirname(__DIR__, 2);
    }

    public function transport(): string
    {
        return $this->transport;
    }

    public static function fromAddress(): string
    {
        $from = trim((string)(getenv('MAIL_FROM') ?: ''));
        if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL)) return $from;
        $host = parse_url((string)(getenv('APP_URL') ?: ''), PHP_URL_HOST) ?: 'localhost';
        return 'no-reply@' . preg_replace('/^www\./', '', $host);
    }

    public static function fromName(): string
    {
        return trim((string)(getenv('MAIL_FROM_NAME') ?: '')) ?: 'Assur Plus';
    }

    /** X-Mailer header: the current brand's name (config/brands.php), ASCII only. */
    public static function mailerName(): string
    {
        $name = function_exists('brand') ? (string)brand('name') : 'Assur Plus';
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        return trim(preg_replace('/[^A-Za-z0-9 .\'-]/', '', $ascii !== false ? $ascii : $name) ?? '') ?: 'Assur Plus';
    }

    /**
     * Sends (or logs) one message to one recipient.
     * @param list<array{name:string, mime:string, content:string}> $attachments
     * @return array{status:string, error:?string, file:?string} status: sent | logged | failed
     */
    public function send(string $to, string $subject, string $html, string $text, array $attachments = [], string $tag = 'mail'): array
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) {
            return ['status' => 'failed', 'error' => 'Adresse e-mail invalide', 'file' => null];
        }
        [$headers, $body] = $this->compose($subject, $html, $text, $attachments);
        $encodedSubject = $this->encodeHeader($subject);

        if ($this->transport === 'log') {
            $dir = $this->root . '/storage/mail';
            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                return ['status' => 'failed', 'error' => 'storage/mail non accessible', 'file' => null];
            }
            $name = date('Ymd-His') . '-' . preg_replace('/[^a-z0-9_-]/i', '', $tag) . '-' . bin2hex(random_bytes(4)) . '.eml';
            $eml = 'To: ' . $to . "\r\nSubject: " . $encodedSubject . "\r\nDate: " . date(DATE_RFC2822) . "\r\n" . $headers . "\r\n\r\n" . $body;
            if (file_put_contents($dir . '/' . $name, $eml) === false) {
                return ['status' => 'failed', 'error' => 'Écriture du fichier .eml impossible', 'file' => null];
            }
            return ['status' => 'logged', 'error' => null, 'file' => $name];
        }

        $error = null;
        set_error_handler(function (int $no, string $message) use (&$error) { $error = $message; return true; });
        try {
            $ok = mail($to, $encodedSubject, $body, $headers);
        } finally {
            restore_error_handler();
        }
        return $ok ? ['status' => 'sent', 'error' => null, 'file' => null]
            : ['status' => 'failed', 'error' => $error ?: 'mail() a échoué', 'file' => null];
    }

    /** @return array{0:string, 1:string} headers (CRLF-separated, no trailing CRLF) and MIME body */
    private function compose(string $subject, string $html, string $text, array $attachments): array
    {
        $from = self::fromAddress();
        $alt = 'alt-' . bin2hex(random_bytes(8));
        $headers = [
            'From: ' . $this->encodeHeader(self::fromName()) . ' <' . $from . '>',
            'Reply-To: ' . $from,
            'MIME-Version: 1.0',
            'X-Mailer: ' . self::mailerName(),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (substr(strrchr($from, '@'), 1) ?: 'localhost') . '>',
        ];
        $altPart = "--$alt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text)) . "--$alt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html)) . "--$alt--\r\n";

        if (!$attachments) {
            $headers[] = "Content-Type: multipart/alternative; boundary=\"$alt\"";
            return [implode("\r\n", $headers), $altPart];
        }
        $mixed = 'mix-' . bin2hex(random_bytes(8));
        $headers[] = "Content-Type: multipart/mixed; boundary=\"$mixed\"";
        $body = "--$mixed\r\nContent-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n" . $altPart;
        foreach ($attachments as $attachment) {
            $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$attachment['name']);
            $mime = preg_match('#^[a-z]+/[a-z0-9.+-]+$#i', (string)$attachment['mime']) ? $attachment['mime'] : 'application/octet-stream';
            $body .= "--$mixed\r\nContent-Type: $mime; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n"
                . "Content-Disposition: attachment; filename=\"$name\"\r\n\r\n" . chunk_split(base64_encode((string)$attachment['content']));
        }
        $body .= "--$mixed--\r\n";
        return [implode("\r\n", $headers), $body];
    }

    private function encodeHeader(string $value): string
    {
        $value = str_replace(["\r", "\n"], ' ', $value);
        return preg_match('/[^\x20-\x7E]/', $value) ? '=?UTF-8?B?' . base64_encode($value) . '?=' : $value;
    }
}
