<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Transactional email baseline (PRD §12.3). Credentials stay in environment
 * only (PRD §13.1). Notification module queues dispatch after core commit.
 */
class Email extends BaseConfig
{
    public string $fromEmail = 'no-reply@fontmarket.invalid';

    public string $fromName = 'FontMarket';

    public string $recipients = '';

    public string $userAgent = 'FontMarket Mailer';

    public string $protocol = 'smtp';

    public string $mailPath = '/usr/sbin/sendmail';

    public string $SMTPHost = '';

    public string $SMTPAuthMethod = 'login';

    public string $SMTPUser = '';

    public string $SMTPPass = '';

    public int $SMTPPort = 587;

    public int $SMTPTimeout = 5;

    public bool $SMTPKeepAlive = false;

    public string $SMTPCrypto = 'tls';

    public bool $wordWrap = true;

    public int $wrapChars = 76;

    public string $mailType = 'html';

    public string $charset = 'UTF-8';

    public bool $validate = true;

    public int $priority = 3;

    public string $CRLF = "\r\n";

    public string $newline = "\r\n";

    public bool $BCCBatchMode = false;

    public int $BCCBatchSize = 200;

    public bool $DSN = false;
}
