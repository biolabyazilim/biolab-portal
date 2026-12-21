<?php
declare(strict_types=1);

namespace Biolab\Core\Mail;

/**
 * Basit SMTP gönderici (ek kütüphane yok): STARTTLS (587) ya da SSL (465), AUTH LOGIN, HTML gövde, UTF-8.
 * Ayar config.php'de (git'e girmez), örnek:
 *   'mail' => ['host' => 'smtp.office365.com', 'port' => 587, 'secure' => 'tls', 'user' => '…', 'password' => '…',
 *              'from' => 'stok@…', 'from_name' => 'Biolab Stok Kontrol'],
 * Şifre yalnızca config.php'de durur; loglara ve hata mesajlarına yazılmaz.
 */
final class SmtpMailer
{
    private $socket = null;

    public function __construct(private array $cfg)
    {
        foreach (array('host', 'port', 'from') as $k) {
            if (empty($cfg[$k])) { throw new \RuntimeException("config.php 'mail' ayarında '" . $k . "' eksik."); }
        }
    }

    /** @param string[] $to */
    public function send(array $to, string $subject, string $html): void
    {
        $to = array_values(array_filter(array_map('trim', $to), fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));
        if (!$to) { throw new \RuntimeException('Geçerli alıcı yok.'); }
        $host = (string) $this->cfg['host'];
        $port = (int) $this->cfg['port'];
        $secure = strtolower((string) ($this->cfg['secure'] ?? ($port === 465 ? 'ssl' : 'tls')));

        $ctx = stream_context_create(array('ssl' => array('peer_name' => $host)));
        $this->socket = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errNo, $errStr, 20,
            STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->socket) { throw new \RuntimeException('SMTP sunucusuna bağlanılamadı: ' . $host . ':' . $port . ' (' . $errStr . ')'); }
        stream_set_timeout($this->socket, 30);
        try {
            $this->expect(220);
            $me = gethostname() ?: 'localhost';
            $this->cmd('EHLO ' . $me, 250);
            if ($secure === 'tls') {
                $this->cmd('STARTTLS', 220);
                if (!stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new \RuntimeException('TLS açılamadı.');
                }
                $this->cmd('EHLO ' . $me, 250);
            }
            if (!empty($this->cfg['user'])) {
                $this->cmd('AUTH LOGIN', 334);
                $this->cmd(base64_encode((string) $this->cfg['user']), 334, 'kullanıcı adı');
                $this->cmd(base64_encode((string) ($this->cfg['password'] ?? '')), 235, 'şifre');
            }
            $from = (string) $this->cfg['from'];
            $this->cmd('MAIL FROM:<' . $from . '>', 250);
            foreach ($to as $a) { $this->cmd('RCPT TO:<' . $a . '>', array(250, 251)); }
            $this->cmd('DATA', 354);
            $this->write($this->message($from, $to, $subject, $html) . "\r\n.");
            $this->expect(250);
            $this->cmd('QUIT', 221);
        } finally {
            fclose($this->socket);
            $this->socket = null;
        }
    }

    private function message(string $from, array $to, string $subject, string $html): string
    {
        $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $name = (string) ($this->cfg['from_name'] ?? '');
        $head = array(
            'Date: ' . date('r'),
            'From: ' . ($name !== '' ? $enc($name) . ' ' : '') . '<' . $from . '>',
            'To: ' . implode(', ', array_map(fn($a) => '<' . $a . '>', $to)),
            'Subject: ' . $enc($subject),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (substr(strrchr($from, '@'), 1) ?: 'localhost') . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        );
        return implode("\r\n", $head) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($html), 76, "\r\n"));
    }

    // $label: hata mesajında komut yerine yazılır (kullanıcı adı ve şifre hataya düşmesin)
    private function cmd(string $line, int|array $ok, ?string $label = null): void
    {
        $this->write($line);
        $this->expect($ok, $label ?? $line);
    }

    private function write(string $s): void
    {
        if (fwrite($this->socket, $s . "\r\n") === false) { throw new \RuntimeException('SMTP bağlantısı koptu.'); }
    }

    private function expect(int|array $ok, ?string $after = null): void
    {
        $reply = '';
        while (($line = fgets($this->socket, 1024)) !== false) {
            $reply .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') { break; }
        }
        $code = (int) substr($reply, 0, 3);
        if (!in_array($code, (array) $ok, true)) {
            throw new \RuntimeException('SMTP hatası' . ($after ? ' (' . $after . ')' : '') . ': ' . trim($reply));
        }
    }
}
