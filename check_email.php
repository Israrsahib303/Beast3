<?php
// --- CRON JOB (Run every 5 minutes) ---
// NayaPay IMAP inbox ko read karta hai aur payments ko 'email_payments' table mein daalta hai

// --- Log file ka path pehle define karein ---
$log_file = __DIR__ . '/../../assets/logs/email_payments.log';

chdir(dirname(__DIR__));
require_once 'config.php';
require_once 'db.php';
require_once 'wallet.class.php'; 
// --- BUG FIX 1: $settings array ko load karne ke liye zaroori hai ---
require_once 'helpers.php'; 
// --- FIX END ---
require_once 'PHPMailer/PHPMailer.php';
require_once 'PHPMailer/SMTP.php';
require_once 'PHPMailer/Exception.php';

$log_message = "Email Check Cron started at " . date('Y-m-d H:i:s') . "\n";

// --- BUG FIX 2: $settings ko $GLOBALS['settings'] se badla ---
// Ab yeh $settings['imap_host'] helpers.php se aayega
$imap_host = $GLOBALS['settings']['imap_host'] ?? '';
$imap_user = $GLOBALS['settings']['imap_user'] ?? '';
$imap_pass = $GLOBALS['settings']['imap_pass'] ?? '';
$imap_port = $GLOBALS['settings']['imap_port'] ?? 993;
$imap_flags = $GLOBALS['settings']['imap_flags'] ?? '/imap/ssl/novalidate-cert';
$imap_mailbox = $GLOBALS['settings']['imap_mailbox'] ?? 'INBOX';
// --- FIX END ---

if (empty($imap_host) || empty($imap_user)) {
    $log_message .= "IMAP settings are not configured in Admin Panel.\n";
    file_put_contents($log_file, $log_message, FILE_APPEND);
    exit($log_message);
}

// 1. IMAP se connect karein
$mailbox = "{{$imap_host}:{$imap_port}{$imap_flags}}{$imap_mailbox}";
$inbox = imap_open($mailbox, $imap_user, $imap_pass);

if (!$inbox) {
    $log_message .= "IMAP connection failed: " . imap_last_error() . "\n";
    file_put_contents($log_file, $log_message, FILE_APPEND);
    exit($log_message);
}

// 2. Sirf NayePay se UNSEEN emails dhoondein
$emails = imap_search($inbox, 'UNSEEN FROM "noreply@nayapay.com"');

if (!$emails) {
    $log_message .= "No new NayaPay emails found.\n";
    imap_close($inbox);
    file_put_contents($log_file, $log_message, FILE_APPEND);
    exit($log_message);
}

$log_message .= count($emails) . " new NayaPay emails found. Processing...\n";
$wallet = new Wallet($db);

// 3. Har email ko process karein
foreach ($emails as $email_number) {
    $body = imap_qprint(imap_body($inbox, $email_number));
    
    $payment_id = null; // Yeh NayaPay ka TXN ID hai
    $amount = null;
    $sender_name = null;
    $sender_phone = null;

    // --- Data Extract Logic (NayaPay format ke mutabik) ---

    // 1. Payment ID (e.g., ID: 0012345678)
    if (preg_match('/ID:\s*(\d+)/', $body, $matches)) {
        $payment_id = trim($matches[1]);
    }

    // 2. Amount (e.g., PKR 500.00)
    if (preg_match('/PKR\s*([\d,\.]+)/', $body, $matches)) {
        $amount = (float)str_replace(',', '', $matches[1]);
    }
    
    // 3. Sender Name (e.g., From: John Doe)
    if (preg_match('/From:\s*(.*?)\s*<br/', $body, $matches)) {
        $sender_name = trim(str_replace("\r\n", " ", $matches[1])); // Extra lines remove karein
    }

    // 4. Sender Phone (e.g., 923001234567)
    if (preg_match('/(\d{12})/', $body, $matches)) {
        $sender_phone = trim($matches[1]);
    }

    // --- Data Validation ---
    if ($payment_id && $amount && $sender_name) {
        
        // 4. Check karein ke yeh Payment ID pehle hi process toh nahi ho chuka
        // --- BUG FIX: Column 'payment_id' ko 'txn_id' karein (add-funds.php ke mutabik) ---
        $stmt_check = $db->prepare("SELECT COUNT(id) FROM email_payments WHERE txn_id = ?");
        $stmt_check->execute([$payment_id]);
        if ($stmt_check->fetchColumn() > 0) {
            $log_message .= "  SKIPPED: Payment ID #$payment_id already exists in DB.\n";
            imap_setflag_full($inbox, $email_number, "\\Seen"); // Seen mark karein
            continue;
        }

        // 5. User dhoondein (Sender ke phone number se)
        $user_id = null;
        if ($sender_phone) {
            // Format 923... to 03...
            $formatted_phone = '0' . substr($sender_phone, 2);
            $stmt_user = $db->prepare("SELECT id FROM users WHERE phone = ?");
            $stmt_user->execute([$formatted_phone]);
            $user_id = $stmt_user->fetchColumn();
        }

        // 6. Database mein save karein
        $stmt_insert = $db->prepare("
            INSERT INTO email_payments 
            (txn_id, amount, sender_name, sender_phone, user_id, status, created_at, raw_email)
            VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)
        ");
        
        $status = $user_id ? 'processed' : 'pending';
        $stmt_insert->execute([$payment_id, $amount, $sender_name, $sender_phone, $user_id, $status, $body]);
        
        $log_message .= "  SUCCESS: Saved Payment ID #$payment_id (Amount: $amount). ";

        // 7. Agar user mil gaya, toh foran wallet credit karein
        if ($user_id) {
            $wallet->addCredit($user_id, $amount, 'auto_nayapay', $payment_id, "NayaPay Auto Deposit from $sender_name");
            $log_message .= "User #$user_id found and credited.\n";
        } else {
            $log_message .= "User not found (Phone: $sender_phone), marked as PENDING.\n";
        }

    } else {
        $log_message .= "  FAILED: Could not parse data from email (Msg No: $email_number). Data found: ID($payment_id), Amount($amount), Name($sender_name)\n";
    }
    
    // Email ko Seen mark karein
    imap_setflag_full($inbox, $email_number, "\\Seen");
}

imap_close($inbox);
$log_message .= "Cron finished at " . date('Y-m-d H:i:s') . "\n\n";
file_put_contents($log_file, $log_message, FILE_APPEND);
echo $log_message;
?>