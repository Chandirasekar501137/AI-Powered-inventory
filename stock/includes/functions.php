<?php

declare(strict_types=1);

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function redirect(string $page, string $message = '', string $type = 'success'): never
{
    if ($message !== '') {
        $_SESSION['flash'] = ['message' => $message, 'type' => $type];
    }
    header('Location: index.php?page=' . urlencode($page));
    exit;
}

function flash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}

function scalar(string $sql, array $params = []): mixed
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement->fetchColumn();
}

function query(string $sql, array $params = []): array
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

function setting(string $key, string $default = ''): string
{
    $value = scalar('SELECT setting_value FROM settings WHERE setting_key = ?', [$key]);
    return $value === false ? $default : (string) $value;
}

function sendVendorEmail(array $vendor, string $subject, string $body): ?string
{
    $from = setting('gmail_email');
    $password = preg_replace('/\s+/', '', setting('gmail_app_password')) ?? '';
    $to = $vendor['email'] ?? '';

    if (setting('gmail_enabled') !== '1') {
        return 'Email sending is disabled. Enable it in Settings.';
    }

    if (!filter_var($from, FILTER_VALIDATE_EMAIL) || $password === '') {
        return 'Enter a valid Gmail address and app password in Settings.';
    }

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return 'The vendor does not have a valid email address.';
    }

    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!is_file($autoload)) {
        return 'PHPMailer is not installed. Run composer install in the project directory.';
    }
    require_once $autoload;

    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
        return 'PHPMailer is missing. Run composer install in the project directory.';
    }

    $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mailer->isSMTP();
        $mailer->Host = 'smtp.gmail.com';
        $mailer->SMTPAuth = true;
        $mailer->Username = $from;
        $mailer->Password = $password;
        $mailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mailer->Port = 587;
        $mailer->CharSet = 'UTF-8';
        $mailer->setFrom($from, 'StockPilot');
        $mailer->addAddress($to, (string) ($vendor['contact_person'] ?? ''));
        $mailer->addReplyTo($from);
        $mailer->Subject = $subject;
        $mailer->Body = $body;
        $mailer->isHTML(false);
        $mailer->send();
        return null;
    } catch (\PHPMailer\PHPMailer\Exception $exception) {
        return $mailer->ErrorInfo !== '' ? $mailer->ErrorInfo : $exception->getMessage();
    }
}

function pageTitle(string $page): string
{
    return match ($page) {
        'items' => 'Item Master',
        'vendors' => 'Vendor Master',
        'purchase_orders' => 'Purchase Orders',
        'po_stock_entry' => 'PO Stock Entry',
        'ai_purchase_order' => 'AI Purchase Order',
        'stock_status' => 'Stock Status',
        'stock_issue' => 'Stock Issue',
        'stock_movement' => 'Stock Movement',
        'settings' => 'Settings',
        default => 'Overview',
    };
}
