<?php

// ============================================================
//  index.php — Bitrix24 Duplicate Contact Detector
//  Pure PHP — no HTML, no UI
//  Run via CLI  : php index.php
//  Run via cron : 0 23 * * * /usr/bin/php /path/to/index.php
// ============================================================

set_time_limit(0);
ini_set('memory_limit', '256M');
date_default_timezone_set('Asia/Kolkata'); // Change to your timezone

// ============================================================
//  CONFIGURATION
// ============================================================
define('B24_WEBHOOK',      'https://test.vortexwebre.com/rest/1/s2avv4lnmgmi8xor/');
define('ADMIN_USER_ID',    1);          // Bitrix24 user ID — report posts to their feed
define('PHONE_MATCH_MODE', 'last10');   // 'last10' (recommended) or 'full'
define('MIN_GROUP_SIZE',   2);          // Min contacts to count as a duplicate group
define('API_PAGE_SIZE',    50);         // Max Bitrix24 allows per call
define('API_CALL_DELAY',   300000);     // 0.3s delay between paginated API calls
define('LOG_FILE',         __DIR__ . '/logs/duplicate-detector.log');

// ============================================================
//  LOGGER
//  Writes timestamped entries to log file + prints to terminal
// ============================================================
class Logger
{
    public static function log(string $level, string $message): void
    {
        $ts   = date('Y-m-d H:i:s');
        $line = "[{$ts}] [{$level}] {$message}" . PHP_EOL;

        // Write to log file
        $logDir = dirname(LOG_FILE);
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }
        file_put_contents(LOG_FILE, $line, FILE_APPEND);

        // Print to terminal with color
        $colors = [
            'INFO'    => "\033[36m",   // cyan
            'SUCCESS' => "\033[32m",   // green
            'ERROR'   => "\033[31m",   // red
            'WARN'    => "\033[33m",   // yellow
            'DEBUG'   => "\033[90m",   // gray
        ];
        $reset = "\033[0m";
        $color = $colors[$level] ?? '';
        echo "{$color}[{$ts}] [{$level}]{$reset} {$message}" . PHP_EOL;
    }

    public static function info(string $msg): void    { self::log('INFO',    $msg); }
    public static function success(string $msg): void { self::log('SUCCESS', $msg); }
    public static function error(string $msg): void   { self::log('ERROR',   $msg); }
    public static function warn(string $msg): void    { self::log('WARN',    $msg); }
    public static function debug(string $msg): void   { self::log('DEBUG',   $msg); }
}

// ============================================================
//  BITRIX24 API CLIENT
//  Handles all REST calls and auto-pagination
// ============================================================
class BitrixClient
{
    private string $webhook;

    public function __construct(string $webhook)
    {
        $this->webhook = rtrim($webhook, '/') . '/';
    }

    // Single API call
    public function call(string $method, array $params = []): array
    {
        $url = $this->webhook . $method;
        Logger::debug("API → {$method} | params: " . json_encode($params));

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        //curl_close($ch);

        if ($curlErr) {
            Logger::error("CURL error on [{$method}]: {$curlErr}");
            throw new RuntimeException("CURL error: {$curlErr}");
        }

        if ($httpCode !== 200) {
            Logger::error("HTTP {$httpCode} returned by [{$method}]");
            throw new RuntimeException("HTTP error {$httpCode} from Bitrix24");
        }

        $decoded = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            Logger::error("JSON decode failed for [{$method}]");
            throw new RuntimeException("Invalid JSON response");
        }

        if (!empty($decoded['error'])) {
            $msg = $decoded['error'] . ': ' . ($decoded['error_description'] ?? '');
            Logger::error("Bitrix24 API error on [{$method}]: {$msg}");
            throw new RuntimeException("API error: {$msg}");
        }

        Logger::debug("API ← {$method} | total: " . ($decoded['total'] ?? 'n/a'));
        return $decoded;
    }

    // Auto-paginated fetch — loops until all records are retrieved
    public function fetchAll(string $method, array $params = []): array
    {
        $all   = [];
        $start = 0;
        $page  = 1;

        do {
            $params['start'] = $start;
            Logger::debug("Paginating [{$method}] — page {$page} (offset {$start})");

            $response = $this->call($method, $params);
            $items    = $response['result'] ?? [];
            $total    = (int)($response['total'] ?? 0);

            $all   = array_merge($all, $items);
            $start += API_PAGE_SIZE;
            $page++;

            if ($start < $total) {
                usleep(API_CALL_DELAY);
            }
        } while ($start < $total);

        Logger::info("Pagination complete for [{$method}] — {$total} total records fetched");
        return $all;
    }

    // Fetch all contacts with the fields we need
    public function getAllContacts(): array
    {
        Logger::info("Fetching all contacts from Bitrix24 CRM...");
        return $this->fetchAll('crm.contact.list', [
            'select' => [
                'ID',
                'NAME',
                'LAST_NAME',
                'SECOND_NAME',
                'PHONE',
                'EMAIL',
                'COMPANY_ID',
                'DATE_CREATE',
                'ASSIGNED_BY_ID',
            ],
        ]);
    }

    // Check if a contact has any linked deals (used for scoring)
    public function contactHasDeals(int $contactId): bool
    {
        Logger::debug("Checking linked deals for contact ID {$contactId}");
        $response = $this->call('crm.deal.list', [
            'filter' => ['CONTACT_ID' => $contactId],
            'select' => ['ID'],
            'start'  => 0,
        ]);
        $hasDeals = !empty($response['result']);
        Logger::debug("Contact ID {$contactId} → has deals: " . ($hasDeals ? 'yes' : 'no'));
        return $hasDeals;
    }

    // Post the duplicate report to the admin's Bitrix24 activity feed
    public function postToFeed(int $userId, string $title, string $message): void
    {
        Logger::info("Posting report to activity feed of User ID {$userId}...");
        $this->call('log.blogpost.add', [
            'POST_TITLE'   => $title,
            'POST_MESSAGE' => $message,
            'SPERM'        => ['U' . $userId], // U = specific user feed
        ]);
        Logger::success("Feed post created successfully for User ID {$userId}");
    }

    // Verify connection and return profile info
    public function getProfile(): array
    {
        return $this->call('profile');
    }

    // Extract base portal URL (strips /rest/1/token/ from webhook)
    public function getPortalUrl(): string
    {
        return rtrim(preg_replace('#/rest/.*#', '', $this->webhook), '/');
    }
}

// ============================================================
//  NORMALIZER
//  Cleans phone numbers and emails for reliable comparison
// ============================================================
class Normalizer
{
    // Normalize a single phone number string
    // Mixed/international: strip non-digits, take last 10 digits
    public static function phone(string $raw, string $mode = 'last10'): ?string
    {
        $digits = preg_replace('/\D/', '', $raw);

        if (empty($digits)) {
            Logger::debug("Phone normalization: empty after stripping — skipping [{$raw}]");
            return null;
        }

        if ($mode === 'last10') {
            // Works for +91-XXXXX-XXXXX, 0XXXXXXXXXX, +1 (555) 123-4567, etc.
            $result = strlen($digits) >= 10 ? substr($digits, -10) : $digits;
            Logger::debug("Phone normalized: [{$raw}] → [{$result}]");
            return $result;
        }

        // 'full' mode: strip leading zeros only
        $result = ltrim($digits, '0') ?: null;
        Logger::debug("Phone normalized (full): [{$raw}] → [{$result}]");
        return $result;
    }

    // Normalize an email address
    public static function email(string $raw): ?string
    {
        $clean = strtolower(trim($raw));
        if (!str_contains($clean, '@')) {
            Logger::debug("Email normalization: no @ symbol — skipping [{$raw}]");
            return null;
        }
        Logger::debug("Email normalized: [{$raw}] → [{$clean}]");
        return $clean;
    }

    // Extract all normalized phones from a contact record
    // Bitrix24 stores phones as: [['VALUE' => '+91 98765 43210', 'VALUE_TYPE' => 'WORK'], ...]
    public static function extractPhones(array $contact, string $mode = 'last10'): array
    {
        $phones = [];
        foreach ($contact['PHONE'] ?? [] as $item) {
            $raw = $item['VALUE'] ?? '';
            if (!$raw) continue;

            $normalized = self::phone($raw, $mode);
            if ($normalized && strlen($normalized) >= 7) {
                $phones[] = $normalized;
            }
        }
        return array_unique($phones);
    }

    // Extract all normalized emails from a contact record
    public static function extractEmails(array $contact): array
    {
        $emails = [];
        foreach ($contact['EMAIL'] ?? [] as $item) {
            $raw = $item['VALUE'] ?? '';
            if (!$raw) continue;

            $normalized = self::email($raw);
            if ($normalized) {
                $emails[] = $normalized;
            }
        }
        return array_unique($emails);
    }

    // Build a readable display name from a contact record
    public static function contactName(array $contact): string
    {
        $parts = array_filter([
            $contact['NAME']        ?? '',
            $contact['SECOND_NAME'] ?? '',
            $contact['LAST_NAME']   ?? '',
        ]);
        return trim(implode(' ', $parts)) ?: '(No Name)';
    }

    // Partially mask a phone/email value in reports (basic privacy)
    public static function maskValue(string $value, string $type): string
    {
        if ($type === 'email' || str_contains($value, '@')) {
            [$local, $domain] = explode('@', $value, 2);
            return substr($local, 0, 1) . str_repeat('*', max(2, strlen($local) - 1)) . '@' . $domain;
        }
        // Phone: show first 5, mask the rest
        return strlen($value) >= 7
            ? substr($value, 0, 5) . str_repeat('X', strlen($value) - 5)
            : $value;
    }
}

// ============================================================
//  UNION-FIND
//  Merges overlapping duplicate groups correctly
//  e.g. A=B on phone AND B=C on email → A, B, C are ONE group
// ============================================================
class UnionFind
{
    private array $parent = [];
    private array $rank   = [];

    public function find(int $x): int
    {
        if (!isset($this->parent[$x])) {
            $this->parent[$x] = $x;
            $this->rank[$x]   = 0;
        }
        // Path compression
        if ($this->parent[$x] !== $x) {
            $this->parent[$x] = $this->find($this->parent[$x]);
        }
        return $this->parent[$x];
    }

    public function union(int $x, int $y): void
    {
        $rx = $this->find($x);
        $ry = $this->find($y);
        if ($rx === $ry) return;

        // Union by rank
        if (($this->rank[$rx] ?? 0) < ($this->rank[$ry] ?? 0)) {
            $this->parent[$rx] = $ry;
        } elseif (($this->rank[$rx] ?? 0) > ($this->rank[$ry] ?? 0)) {
            $this->parent[$ry] = $rx;
        } else {
            $this->parent[$ry] = $rx;
            $this->rank[$rx]   = ($this->rank[$rx] ?? 0) + 1;
        }
    }

    public function getAllMembers(): array
    {
        $groups = [];
        foreach (array_keys($this->parent) as $id) {
            $groups[$this->find($id)][] = $id;
        }
        return $groups;
    }
}

// ============================================================
//  DUPLICATE FINDER
//  Groups contacts into duplicate sets and scores which to keep
// ============================================================
class DuplicateFinder
{
    private array $contacts;
    private string $phoneMode;
    private BitrixClient $client;

    public function __construct(array $contacts, BitrixClient $client, string $phoneMode = 'last10')
    {
        $this->contacts  = $contacts;
        $this->client    = $client;
        $this->phoneMode = $phoneMode;
    }

    public function findGroups(): array
    {
        Logger::info("Building phone/email lookup maps for " . count($this->contacts) . " contacts...");

        $phoneMap     = [];
        $emailMap     = [];
        $contactIndex = [];

        foreach ($this->contacts as $contact) {
            $id = (int)$contact['ID'];
            $contactIndex[$id] = $contact;

            foreach (Normalizer::extractPhones($contact, $this->phoneMode) as $phone) {
                $phoneMap[$phone][] = $id;
            }
            foreach (Normalizer::extractEmails($contact) as $email) {
                $emailMap[$email][] = $id;
            }
        }

        $uniquePhones = count($phoneMap);
        $uniqueEmails = count($emailMap);
        Logger::info("Unique normalized phones: {$uniquePhones} | emails: {$uniqueEmails}");

        // Build union-find from matching phone/email groups
        $uf        = new UnionFind();
        $matchMeta = [];

        foreach ($phoneMap as $phone => $ids) {
            if (count($ids) < MIN_GROUP_SIZE) continue;
            Logger::debug("Phone duplicate: [{$phone}] → contact IDs: " . implode(', ', $ids));
            $this->unionAll($uf, $ids, $matchMeta, 'phone', $phone);
        }

        foreach ($emailMap as $email => $ids) {
            if (count($ids) < MIN_GROUP_SIZE) continue;
            Logger::debug("Email duplicate: [{$email}] → contact IDs: " . implode(', ', $ids));
            $this->unionAll($uf, $ids, $matchMeta, 'email', $email);
        }

        // Collect and resolve groups
        $groups = [];
        foreach ($uf->getAllMembers() as $root => $members) {
            if (count($members) < MIN_GROUP_SIZE) continue;

            // Determine match type (phone / email / both)
            $matchTypes = $matchValues = [];
            foreach ($members as $id) {
                foreach ($members as $otherId) {
                    if ($id >= $otherId) continue;
                    $key = min($id, $otherId) . '_' . max($id, $otherId);
                    if (!empty($matchMeta[$key])) {
                        $matchTypes[]  = $matchMeta[$key]['type'];
                        $matchValues[] = $matchMeta[$key]['value'];
                    }
                }
            }
            $matchTypes  = array_unique($matchTypes);
            $matchValues = array_unique($matchValues);
            $matchType   = count($matchTypes) > 1 ? 'both' : ($matchTypes[0] ?? 'unknown');

            // Get full contact records for group members
            $groupContacts = array_values(array_filter(
                array_map(fn($id) => $contactIndex[$id] ?? null, $members)
            ));

            Logger::info("Scoring group of " . count($groupContacts) . " contacts (root ID: {$root}) | match: {$matchType}");
            $scored   = $this->scoreContacts($groupContacts);
            $masterId = $scored[0]['id'];

            Logger::success("Group resolved → Master: ID {$masterId} (score: {$scored[0]['score']}) | match: {$matchType}");

            $groups[] = [
                'match_type'   => $matchType,
                'match_values' => $matchValues,
                'contacts'     => $scored,
                'master_id'    => $masterId,
            ];
        }

        // Sort: largest groups first
        usort($groups, fn($a, $b) => count($b['contacts']) - count($a['contacts']));
        Logger::info("Duplicate detection complete — " . count($groups) . " group(s) found");

        return $groups;
    }

    // Score contacts in a group — highest score = suggested master to keep
    private function scoreContacts(array $contacts): array
    {
        $scored = [];

        foreach ($contacts as $contact) {
            $id      = (int)$contact['ID'];
            $score   = 0;
            $reasons = [];

            if (!empty($contact['COMPANY_ID'])) { $score += 5;  $reasons[] = 'has company'; }
            if (!empty($contact['LAST_NAME']))   { $score += 3;  $reasons[] = 'has last name'; }

            $phoneCount = count($contact['PHONE'] ?? []);
            if ($phoneCount > 0) { $score += $phoneCount * 2; $reasons[] = "{$phoneCount} phone(s)"; }

            $emailCount = count($contact['EMAIL'] ?? []);
            if ($emailCount > 0) { $score += $emailCount * 2; $reasons[] = "{$emailCount} email(s)"; }

            Logger::debug("Contact ID {$id} base score: {$score} | reasons: " . implode(', ', $reasons));

            $scored[] = [
                'id'         => $id,
                'contact'    => $contact,
                'score'      => $score,
                'created_at' => strtotime($contact['DATE_CREATE'] ?? 'now'),
                'reasons'    => $reasons,
            ];
        }

        // Initial sort before deal check
        usort($scored, fn($a, $b) => $b['score'] !== $a['score']
            ? $b['score'] - $a['score']
            : $a['created_at'] - $b['created_at']
        );

        // Check deals only for top 2 candidates to save API calls
        foreach (array_slice($scored, 0, 2, true) as $i => &$item) {
            try {
                if ($this->client->contactHasDeals($item['id'])) {
                    $item['score']   += 10;
                    $item['reasons'][] = 'has deals';
                    Logger::debug("Contact ID {$item['id']} has linked deals → +10 score");
                }
                usleep(200000); // 0.2s between deal checks
            } catch (RuntimeException $e) {
                Logger::warn("Could not check deals for contact ID {$item['id']}: " . $e->getMessage());
            }
        }

        // Final sort after deal scoring
        usort($scored, fn($a, $b) => $b['score'] !== $a['score']
            ? $b['score'] - $a['score']
            : $a['created_at'] - $b['created_at']
        );

        return $scored;
    }

    private function unionAll(UnionFind $uf, array $ids, array &$matchMeta, string $type, string $value): void
    {
        $first = $ids[0];
        for ($i = 1; $i < count($ids); $i++) {
            $uf->union($first, $ids[$i]);
            $key             = min($first, $ids[$i]) . '_' . max($first, $ids[$i]);
            $matchMeta[$key] = ['type' => $type, 'value' => $value];
        }
    }
}

// ============================================================
//  REPORTER
//  Formats the duplicate groups and posts to Bitrix24 feed
// ============================================================
class Reporter
{
    private BitrixClient $client;
    private int $adminUserId;
    private string $portalUrl;

    public function __construct(BitrixClient $client, int $adminUserId)
    {
        $this->client      = $client;
        $this->adminUserId = $adminUserId;
        $this->portalUrl   = $client->getPortalUrl();
    }

    public function post(array $groups, int $totalScanned): void
    {
        $totalGroups   = count($groups);
        $totalAffected = array_sum(array_map(fn($g) => count($g['contacts']), $groups));
        $date          = date('d M Y');

        $title = $totalGroups === 0
            ? "✅ Duplicate Report — {$date} — CRM is Clean!"
            : "⚠️ Duplicate Report — {$date} — {$totalGroups} Group(s) Found";

        Logger::info("Building report | groups: {$totalGroups} | affected contacts: {$totalAffected}");
        $message = $this->buildMessage($groups, $totalScanned, $totalGroups, $totalAffected);

        $this->client->postToFeed($this->adminUserId, $title, $message);
    }

    private function buildMessage(array $groups, int $totalScanned, int $totalGroups, int $totalAffected): string
    {
        $date  = date('d M Y, h:i A');
        $lines = [];

        $lines[] = "🔍 DUPLICATE CONTACT SCAN REPORT";
        $lines[] = "📅 {$date}";
        $lines[] = str_repeat('─', 44);
        $lines[] = "📊 Total contacts scanned : {$totalScanned}";
        $lines[] = "👥 Duplicate groups found  : {$totalGroups}";
        $lines[] = "⚠️  Contacts affected       : {$totalAffected}";
        $lines[] = str_repeat('─', 44);

        if ($totalGroups === 0) {
            $lines[] = "";
            $lines[] = "🎉 No duplicate contacts found. CRM is clean!";
            $lines[] = "Next scan: tomorrow night at 11:00 PM.";
            return implode("\n", $lines);
        }

        $lines[] = "";

        foreach ($groups as $i => $group) {
            $num    = $i + 1;
            $type   = strtoupper($group['match_type']);
            $vals   = implode(', ', array_map(
                fn($v) => Normalizer::maskValue($v, $group['match_type']),
                $group['match_values']
            ));

            $lines[] = "GROUP #{$num} — Matched on {$type} ({$vals})";

            foreach ($group['contacts'] as $item) {
                $id      = $item['id'];
                $name    = Normalizer::contactName($item['contact']);
                $score   = $item['score'];
                $reasons = implode(', ', $item['reasons']);
                $created = date('d M Y', $item['created_at']);
                $url     = "{$this->portalUrl}/crm/contact/details/{$id}/";

                if ($id === $group['master_id']) {
                    $lines[] = "  ✅ KEEP   → {$name} (ID: {$id}) | Score: {$score} [{$reasons}]";
                } else {
                    $lines[] = "  ⚠️  REVIEW → {$name} (ID: {$id}) | Score: {$score} | Created: {$created}";
                }
                $lines[] = "     🔗 {$url}";
            }

            $lines[] = "";
        }

        $lines[] = str_repeat('─', 44);
        $lines[] = "📌 HOW TO MERGE:";
        $lines[] = "  1. Open the contact marked ✅ KEEP";
        $lines[] = "  2. Click ··· (More) → Merge Duplicates";
        $lines[] = "  3. Select the ⚠️ REVIEW contacts";
        $lines[] = "  4. Confirm — deals, tasks, history all merge";
        $lines[] = "";
        $lines[] = "🤖 Auto-generated | Next scan: tomorrow at 11 PM";

        return implode("\n", $lines);
    }
}

// ============================================================
//  MAIN
// ============================================================
function main(): void
{
    $startTime = microtime(true);

    Logger::info("========================================");
    Logger::info("Bitrix24 Duplicate Detector — Starting");
    Logger::info("PHP version : " . PHP_VERSION);
    Logger::info("Timezone    : " . date_default_timezone_get());
    Logger::info("Phone mode  : " . PHONE_MATCH_MODE);
    Logger::info("Min group   : " . MIN_GROUP_SIZE);
    Logger::info("Log file    : " . LOG_FILE);
    Logger::info("========================================");

    $client = new BitrixClient(B24_WEBHOOK);

    // Step 1 — Verify API connection
    Logger::info("Step 1/4 — Verifying Bitrix24 connection...");
    try {
        $profile = $client->getProfile();
        $name    = trim(($profile['result']['NAME'] ?? '') . ' ' . ($profile['result']['LAST_NAME'] ?? ''));
        $uid     = $profile['result']['ID'] ?? '?';
        Logger::success("Connected as: {$name} (ID: {$uid})");
    } catch (RuntimeException $e) {
        Logger::error("Connection failed: " . $e->getMessage());
        Logger::error("Check B24_WEBHOOK in config — aborting");
        exit(1);
    }

    // Step 2 — Fetch all contacts
    Logger::info("Step 2/4 — Fetching all contacts...");
    try {
        $contacts = $client->getAllContacts();
        $total    = count($contacts);
        Logger::success("Fetched {$total} contacts");
    } catch (RuntimeException $e) {
        Logger::error("Failed to fetch contacts: " . $e->getMessage());
        exit(1);
    }

    if ($total === 0) {
        Logger::warn("No contacts in CRM — nothing to scan. Exiting.");
        exit(0);
    }

    // Step 3 — Find duplicates
    Logger::info("Step 3/4 — Running duplicate detection...");
    try {
        $finder = new DuplicateFinder($contacts, $client, PHONE_MATCH_MODE);
        $groups = $finder->findGroups();
    } catch (RuntimeException $e) {
        Logger::error("Duplicate detection failed: " . $e->getMessage());
        exit(1);
    }

    Logger::success("Detection done — " . count($groups) . " duplicate group(s) found");

    // Step 4 — Post report to Bitrix24 feed
    Logger::info("Step 4/4 — Posting report to Bitrix24 feed...");
    try {
        $reporter = new Reporter($client, ADMIN_USER_ID);
        $reporter->post($groups, $total);
    } catch (RuntimeException $e) {
        Logger::error("Failed to post report: " . $e->getMessage());
        exit(1);
    }

    $duration = round(microtime(true) - $startTime, 2);
    Logger::info("========================================");
    Logger::success("All done! Duration: {$duration}s");
    Logger::info("Check your Bitrix24 activity feed for the report");
    Logger::info("Log saved to: " . LOG_FILE);
    Logger::info("========================================");
}

main();