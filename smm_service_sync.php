<?php
// --- CRON JOB (Run every 24 hours) ---
// Yeh script provider se services fetch karti hai aur hamari DB mein sync karti hai

// --- BUG FIX: Log file ka path pehle define karein ---
$log_file = __DIR__ . '/../../assets/logs/smm_service_sync.log';
// --- FIX END ---

// --- BUG FIX: chdir() ko zaroori files require karne ke baad call karein ---
// Pehle zaroori files include karein
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php'; // YEH $db banata hai
require_once __DIR__ . '/../smm_api.class.php';
require_once __DIR__ . '/../helpers.php'; // YEH $settings banata hai

// Ab directory change karein (agar zaroorat hai, waise ab nahi hai)
// chdir(dirname(__DIR__)); // Iski ab zaroorat nahi kyunki humne __DIR__ use kiya hai

$log_message = "Service Sync Cron started at " . date('Y-m-d H:i:s') . "\n";

try {
    // 1. Provider
    // --- BUG FIX: $db variable ab mojood hai ---
    $stmt_provider = $db->prepare("SELECT * FROM smm_providers WHERE is_active = 1 LIMIT 1");
    $stmt_provider->execute();
    $provider = $stmt_provider->fetch();

    if (!$provider) {
        throw new Exception('No active SMM provider found.');
    }
    
    $api = new SmmApi($provider['api_url'], $provider['api_key']);
    $provider_id = $provider['id'];
    
    // Profit margin (e.g., 1.5 = 50% profit)
    // Ab yeh $settings['smm_profit_margin'] helpers.php se aayega
    $profit_margin = (float)($settings['smm_profit_margin'] ?? 1.5);
    if ($profit_margin <= 1) {
        $profit_margin = 1.5; // Default 50%
    }
    
    // 2. API se services fetch karein
    $result = $api->getServices();
    if (!$result['success']) {
        throw new Exception($result['error'] ?? 'Failed to fetch services from API.');
    }
    
    $api_services = $result['services'];
    $log_message .= "Fetched " . count($api_services) . " services from provider.\n";
    
    // 3. Hamari DB se mojooda services fetch karein
    $stmt_db = $db->prepare("SELECT * FROM smm_services WHERE provider_id = ?");
    $stmt_db->execute([$provider_id]);
    
    // --- BUG FIX: Invalid PDO Constant Ko Fix Kiya ---
    $db_services_raw = $stmt_db->fetchAll(PDO::FETCH_ASSOC);
    $db_services = [];
    foreach ($db_services_raw as $service) {
        $db_services[$service['service_id']] = $service; // Array ko service_id se key banaya
    }
    // --- FIX END ---
    
    // 4. Update/Insert ke liye SQL tayyar karein
    $stmt_insert = $db->prepare("
        INSERT INTO smm_services 
        (provider_id, service_id, name, category, service_type, base_price, service_rate, min, max, dripfeed, old_price, is_active, last_synced_at)
        VALUES 
        (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, 1, NOW())
    ");
    
    $stmt_update = $db->prepare("
        UPDATE smm_services SET
        name = ?, category = ?, service_type = ?, base_price = ?, service_rate = ?, 
        min = ?, max = ?, dripfeed = ?, old_price = ?, is_active = 1, last_synced_at = NOW()
        WHERE id = ?
    ");

    $processed_service_ids = [];
    $new_count = 0;
    $updated_count = 0;

    // 5. Har service ko process karein
    foreach ($api_services as $api_service) {
        // --- Robustness FIX: Agar service ID ya rate na ho toh crash na ho ---
        if (empty($api_service['service']) || !isset($api_service['rate'])) {
            $log_message .= "  SKIPPED: Invalid service data (missing ID or rate): " . json_encode($api_service) . "\n";
            continue;
        }
        // --- FIX END ---

        $provider_service_id = $api_service['service'];
        $processed_service_ids[] = $provider_service_id;
        
        // Data extract karein (fallbacks ke saath)
        $name = $api_service['name'] ?? 'N/A';
        $category = $api_service['category'] ?? 'Default';
        $type = $api_service['type'] ?? 'Standard';
        $base_price = (float)$api_service['rate']; // Provider ki qeemat (per 1000)
        $min = $api_service['min'] ?? 1;
        $max = $api_service['max'] ?? 10000;
        $dripfeed = $api_service['dripfeed'] ?? false;
        
        // Hamari qeemat calculate karein (profit margin ke saath)
        $our_price = $base_price * $profit_margin;
        
        if (isset($db_services[$provider_service_id])) {
            // --- UPDATE ---
            $db_service = $db_services[$provider_service_id];
            $old_price = $db_service['service_rate']; // Hamari purani qeemat
            
            // Agar qeemat badli hai, toh 'old_price' set karein
            $price_to_save_as_old = ($our_price != $old_price) ? $old_price : $db_service['old_price'];
            
            $stmt_update->execute([
                $name, $category, $type, $base_price, $our_price,
                $min, $max, $dripfeed, $price_to_save_as_old,
                $db_service['id']
            ]);
            $updated_count++;
            
        } else {
            // --- INSERT ---
            $stmt_insert->execute([
                $provider_id, $provider_service_id, $name, $category, $type,
                $base_price, $our_price, $min, $max, $dripfeed
            ]);
            $new_count++;
        }
    }
    
    $log_message .= "  Inserted: $new_count new services.\n";
    $log_message .= "  Updated: $updated_count existing services.\n";

    // 6. Purani (disabled) services ko mark karein
    $disabled_count = 0;
    foreach ($db_services as $db_service) {
        if (!in_array($db_service['service_id'], $processed_service_ids)) {
            // Yeh service API se remove ho gayi hai, isse disable karein
            $db->prepare("UPDATE smm_services SET is_active = 0 WHERE id = ?")->execute([$db_service['id']]);
            $disabled_count++;
        }
    }
    $log_message .= "  Disabled: $disabled_count obsolete services.\n";
    
    // 7. SMM Categories ko bhi sync karein
    $db->query("
        INSERT INTO smm_categories (name, is_active)
        SELECT DISTINCT category, 1
        FROM smm_services s
        WHERE s.is_active = 1 AND NOT EXISTS (
            SELECT 1 FROM smm_categories c WHERE c.name = s.category
        )
    ");
    $log_message .= "Synced SMM categories.\n";

} catch (Exception $e) {
    $log_message .= "CRITICAL ERROR: " . $e->getMessage() . "\n";
}

$log_message .= "Cron finished at " . date('Y-m-d H:i:s') . "\n\n";
file_put_contents($log_file, $log_message, FILE_APPEND);
echo $log_message;
?>