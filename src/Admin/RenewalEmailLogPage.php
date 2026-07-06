<?php
/**
 * Renewal Email Log Page
 * 
 * Admin page displaying sent renewal emails and upcoming renewals dashboard.
 * Provides visibility into the renewal reminder system and member status.
 * 
 * @package UpstateInternational\LGL
 * @since 2.3.0
 */

namespace UpstateInternational\LGL\Admin;

use UpstateInternational\LGL\LGL\Helper;
use UpstateInternational\LGL\Memberships\MembershipUserManager;

/**
 * RenewalEmailLogPage Class
 * 
 * Handles the admin page for viewing sent renewal emails and upcoming renewals
 */
class RenewalEmailLogPage {
    
    /**
     * Helper service
     * 
     * @var Helper
     */
    private Helper $helper;
    
    /**
     * Operational data manager
     * 
     * @var OperationalDataManager
     */
    private OperationalDataManager $operationalData;
    
    /**
     * Membership user manager
     * 
     * @var MembershipUserManager
     */
    private MembershipUserManager $userManager;
    
    /**
     * Constructor
     * 
     * @param Helper $helper Helper service
     * @param OperationalDataManager $operationalData Operational data manager
     * @param MembershipUserManager $userManager Membership user manager
     */
    public function __construct(
        Helper $helper,
        OperationalDataManager $operationalData,
        MembershipUserManager $userManager
    ) {
        $this->helper = $helper;
        $this->operationalData = $operationalData;
        $this->userManager = $userManager;
    }
    
    /**
     * Handle admin actions (clear logs, export, etc.)
     * 
     * Actions redirect with message params in URL (bulletproof - no database/transients)
     * 
     * @return void
     */
    private function handleAdminActions(): void {
        $this->helper->debug('📧 RenewalEmailLogPage: handleAdminActions() called', [
            'POST_keys' => array_keys($_POST),
            'GET_keys' => array_keys($_GET),
            'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? 'unknown'
        ]);
        
        // Clear old logs action
        if (isset($_POST['lgl_clear_old_emails'])) {
            $this->helper->info('📧 RenewalEmailLogPage: Clear action detected!');
            
            if (!check_admin_referer('lgl_renewal_log_actions')) {
                $this->helper->error('📧 RenewalEmailLogPage: Nonce check failed for clear action');
                return;
            }
            
            $days_to_keep = absint($_POST['days_to_keep'] ?? 90);
            $this->helper->info('📧 RenewalEmailLogPage: Clearing old emails', ['days_to_keep' => $days_to_keep]);
            
            $removed = $this->operationalData->clearOldSentEmails($days_to_keep);
            $this->helper->info('📧 RenewalEmailLogPage: Cleared old emails', ['removed_count' => $removed]);
            
            // Redirect with message in URL (bulletproof - no database needed)
            $redirect_url = admin_url('admin.php?page=lgl-renewal-log&tab=summary&lgl_action=cleared&lgl_count=' . $removed . '&lgl_days=' . $days_to_keep);
            $this->helper->debug('📧 RenewalEmailLogPage: Redirecting after clear', ['redirect_url' => $redirect_url]);
            wp_safe_redirect($redirect_url);
            exit;
        }
        
        // Populate historical data from member logs action
        if (isset($_POST['lgl_populate_historical'])) {
            $this->helper->info('📧 RenewalEmailLogPage: Populate action detected!');
            
            if (!check_admin_referer('lgl_renewal_log_actions')) {
                $this->helper->error('📧 RenewalEmailLogPage: Nonce check failed for populate action');
                return;
            }
            
            $this->helper->info('📧 RenewalEmailLogPage: Starting historical population');
            
            $count = $this->populateHistoricalFromMemberLogs();
            $this->helper->info('📧 RenewalEmailLogPage: Populated historical emails', ['count' => $count]);
            
            // Redirect with message in URL (bulletproof - no database needed)
            $redirect_url = admin_url('admin.php?page=lgl-renewal-log&tab=summary&lgl_action=populated&lgl_count=' . $count);
            $this->helper->debug('📧 RenewalEmailLogPage: Redirecting after populate', ['redirect_url' => $redirect_url]);
            wp_safe_redirect($redirect_url);
            exit;
        }
        
        // Export to CSV action
        if (isset($_GET['action']) && $_GET['action'] === 'export_csv' && check_admin_referer('lgl_export_emails')) {
            $this->helper->info('📧 RenewalEmailLogPage: Starting CSV export');
            $this->exportEmailsToCsv();
            exit; // exportEmailsToCsv will output and exit
        }
        
        // Send renewal email now action (AJAX or regular POST)
        if (isset($_POST['lgl_send_renewal_now'])) {
            $this->helper->info('📧 RenewalEmailLogPage: Send Now action detected!');
            
            if (!check_admin_referer('lgl_send_renewal_email')) {
                $this->helper->error('📧 RenewalEmailLogPage: Nonce check failed for send action');
                if (wp_doing_ajax()) {
                    wp_send_json_error(['message' => 'Security check failed']);
                }
                return;
            }
            
            $user_id = absint($_POST['user_id'] ?? 0);
            if (!$user_id) {
                if (wp_doing_ajax()) {
                    wp_send_json_error(['message' => 'Invalid user ID']);
                }
                return;
            }
            
            $result = $this->sendRenewalEmailNow($user_id);
            
            if (wp_doing_ajax()) {
                if ($result['success']) {
                    wp_send_json_success($result);
                } else {
                    wp_send_json_error($result);
                }
            } else {
                // Non-AJAX: redirect with message
                $redirect_url = admin_url('admin.php?page=lgl-renewal-log&tab=upcoming&lgl_action=email_sent&lgl_count=' . ($result['success'] ? 1 : 0) . '&lgl_email=' . urlencode($result['email'] ?? ''));
                wp_safe_redirect($redirect_url);
                exit;
            }
        }
    }
    
    /**
     * Send a renewal email immediately for a specific user
     * 
     * Dynamically selects the appropriate template based on days until renewal
     * Includes rate limiting to prevent accidental email spam.
     * 
     * @param int $user_id WordPress user ID
     * @return array Result with success status and message
     */
    private function sendRenewalEmailNow(int $user_id): array {
        $this->helper->info('📧 RenewalEmailLogPage: sendRenewalEmailNow() called', ['user_id' => $user_id]);
        
        // Rate limiting: Check if we've sent to this user in the last 5 minutes
        $rate_limit_key = 'lgl_send_rate_' . $user_id;
        $last_sent = get_transient($rate_limit_key);
        if ($last_sent) {
            $minutes_ago = round((time() - $last_sent) / 60, 1);
            return [
                'success' => false,
                'message' => sprintf('Rate limited: Email sent to this user %s minutes ago. Please wait.', $minutes_ago)
            ];
        }
        
        // Get user data
        $user = get_userdata($user_id);
        if (!$user) {
            return [
                'success' => false,
                'message' => 'User not found'
            ];
        }
        
        // Get renewal date
        $renewal_timestamp = get_user_meta($user_id, 'user-membership-renewal-date', true);
        if (!$renewal_timestamp) {
            return [
                'success' => false,
                'message' => 'No renewal date found for user',
                'email' => $user->user_email
            ];
        }
        
        // Calculate days until renewal
        $now = new \DateTime();
        $renewal = new \DateTime('@' . $renewal_timestamp);
        $interval = $now->diff($renewal);
        $days_until_renewal = (int) $interval->format('%r%a');
        
        $this->helper->debug('📧 RenewalEmailLogPage: Calculated days until renewal', [
            'user_id' => $user_id,
            'renewal_date' => $renewal->format('Y-m-d'),
            'days_until_renewal' => $days_until_renewal
        ]);
        
        // Get user details
        $first_name = get_user_meta($user_id, 'first_name', true) ?: $user->display_name;
        $last_name = get_user_meta($user_id, 'last_name', true) ?: '';
        $membership_level = get_user_meta($user_id, 'user-membership-level', true) ?: '';
        
        // Get the mailer from service container
        try {
            $container = \UpstateInternational\LGL\Core\ServiceContainer::getInstance();
            $mailer = $container->get('memberships.notification_mailer');
            
            // Prepare additional data
            $additional_data = [
                'user_id' => $user_id,
                'last_name' => $last_name,
                'renewal_date' => $renewal->format('Y-m-d'),
                'membership_level' => $membership_level,
                'manual_send' => true // Flag to indicate admin-initiated send
            ];
            
            // Send the email
            $sent = $mailer->sendRenewalNotification(
                $user->user_email,
                $first_name,
                $days_until_renewal,
                $additional_data
            );
            
            if ($sent) {
                $email_type = $this->getEmailTypeForDays($days_until_renewal);
                $this->helper->info('📧 RenewalEmailLogPage: Manual email sent successfully', [
                    'user_id' => $user_id,
                    'email' => $user->user_email,
                    'days' => $days_until_renewal,
                    'type' => $email_type
                ]);
                
                // Set rate limit transient (5 minute cooldown per user)
                set_transient($rate_limit_key, time(), 5 * MINUTE_IN_SECONDS);
                
                return [
                    'success' => true,
                    'message' => sprintf('✅ Sent "%s" email to %s', $this->formatEmailType($email_type), $user->user_email),
                    'email' => $user->user_email,
                    'email_type' => $email_type,
                    'days' => $days_until_renewal,
                    'timestamp' => current_time('mysql')
                ];
            } else {
                return [
                    'success' => false,
                    'message' => 'Failed to send email - check logs for details',
                    'email' => $user->user_email
                ];
            }
            
        } catch (\Exception $e) {
            $this->helper->error('📧 RenewalEmailLogPage: Error sending manual email', [
                'error' => $e->getMessage(),
                'user_id' => $user_id
            ]);
            
            return [
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
                'email' => $user->user_email
            ];
        }
    }
    
    /**
     * Get email type label for days until renewal
     * 
     * @param int $days Days until renewal
     * @return string Email type
     */
    private function getEmailTypeForDays(int $days): string {
        if ($days >= 30) return '30_day_reminder';
        if ($days >= 14) return '14_day_reminder';
        if ($days >= 7) return '7_day_reminder';
        if ($days >= 0) return 'renewal_day';
        if ($days >= -7) return 'grace_period_reminder';
        if ($days >= -30) return 'overdue_reminder';
        return 'deactivation_notice';
    }
    
    /**
     * Render admin notices (from URL query params - bulletproof approach)
     * 
     * No database or transients - message travels in URL
     * 
     * @return void
     */
    private function renderNotices(): void {
        // Check URL params for action result (bulletproof - no database needed)
        $action = sanitize_text_field($_GET['lgl_action'] ?? '');
        $count = absint($_GET['lgl_count'] ?? 0);
        $days = absint($_GET['lgl_days'] ?? 90);
        
        $this->helper->debug('📧 RenewalEmailLogPage: renderNotices() checking URL params', [
            'lgl_action' => $action,
            'lgl_count' => $count,
            'lgl_days' => $days,
            'full_query_string' => $_SERVER['QUERY_STRING'] ?? ''
        ]);
        
        if (empty($action)) {
            return;
        }
        
        // Build message based on action
        $message = '';
        $email = sanitize_text_field($_GET['lgl_email'] ?? '');
        
        switch ($action) {
            case 'cleared':
                $message = sprintf('✓ Cleared %d old email log entries (kept last %d days).', $count, $days);
                break;
            case 'populated':
                $message = sprintf('✓ Populated %d historical email records from membership status logs.', $count);
                break;
            case 'email_sent':
                if ($count > 0) {
                    $message = sprintf('✅ Renewal email sent successfully to %s', $email);
                } else {
                    $message = sprintf('❌ Failed to send renewal email to %s', $email);
                }
                break;
            default:
                return;
        }
        
        $this->helper->info('📧 RenewalEmailLogPage: Displaying notice', ['message' => $message]);
        
        // Output notice (simple HTML - no JavaScript auto-dismiss)
        ?>
        <div class="lgl-notice lgl-notice-success" style="
            padding: 12px 15px;
            margin: 15px 0;
            background: #d4edda;
            border-left: 4px solid #28a745;
            border-radius: 4px;
            color: #155724;
            font-weight: 500;
        ">
            <?php echo esc_html($message); ?>
        </div>
        <?php
    }
    
    /**
     * Populate historical email records from membership status logs
     * 
     * This scans the existing ui_membership_status_logs for entries that indicate
     * email sends (like notification, renewal_date changes) and creates corresponding
     * entries in the sent emails log.
     * 
     * @return int Number of records populated
     */
    private function populateHistoricalFromMemberLogs(): int {
        $this->helper->info('📧 RenewalEmailLogPage: populateHistoricalFromMemberLogs() started');
        
        $count = 0;
        $existing_emails = $this->operationalData->getSentRenewalEmails();
        $existing_keys = [];
        
        $this->helper->debug('📧 RenewalEmailLogPage: Existing emails count', [
            'existing_count' => count($existing_emails)
        ]);
        
        // Build a set of existing email keys to avoid duplicates
        foreach ($existing_emails as $email) {
            $key = ($email['user_id'] ?? 0) . '_' . ($email['timestamp'] ?? '');
            $existing_keys[$key] = true;
        }
        
        // Get membership status logs
        $status_logs = get_option('ui_membership_status_logs', []);
        
        $this->helper->debug('📧 RenewalEmailLogPage: Status logs found', [
            'log_count' => count($status_logs),
            'sample_log' => !empty($status_logs) ? $status_logs[0] : 'No logs found'
        ]);
        
        foreach ($status_logs as $log) {
            // Skip if no user_id or timestamp
            if (empty($log['user_id']) || empty($log['timestamp'])) {
                continue;
            }
            
            // Check if this looks like an email-related entry
            $change_type = $log['change_type'] ?? '';
            if (!in_array($change_type, ['subscription_status', 'renewal_date', 'membership_activated', 'membership_deactivated'])) {
                continue;
            }
            
            // Skip if we already have this entry
            $timestamp_mysql = date('Y-m-d H:i:s', $log['timestamp']);
            $key = $log['user_id'] . '_' . $timestamp_mysql;
            if (isset($existing_keys[$key])) {
                continue;
            }
            
            // Get user details
            $user = get_userdata($log['user_id']);
            if (!$user) {
                continue;
            }
            
            // Map change type to email type
            $email_type = 'renewal_reminder';
            if ($change_type === 'membership_deactivated') {
                $email_type = 'deactivation_notice';
            } elseif ($change_type === 'membership_activated') {
                $email_type = 'activation_notice';
            }
            
            // Get renewal date from user meta
            $renewal_timestamp = get_user_meta($log['user_id'], 'user-membership-renewal-date', true);
            $renewal_date = $renewal_timestamp ? date('Y-m-d', (int) $renewal_timestamp) : '';
            
            // Calculate days until renewal at time of log
            $days_until_renewal = 0;
            if ($renewal_timestamp) {
                $log_date = new \DateTime('@' . $log['timestamp']);
                $renewal = new \DateTime('@' . $renewal_timestamp);
                $interval = $log_date->diff($renewal);
                $days_until_renewal = (int) $interval->format('%r%a');
            }
            
            // Add the historical email record
            $this->operationalData->addSentRenewalEmail([
                'timestamp' => $timestamp_mysql,
                'user_id' => $log['user_id'],
                'user_email' => $user->user_email,
                'user_name' => trim(get_user_meta($log['user_id'], 'first_name', true) . ' ' . get_user_meta($log['user_id'], 'last_name', true)),
                'email_type' => $email_type,
                'days_until_renewal' => $days_until_renewal,
                'renewal_date' => $renewal_date,
                'membership_level' => get_user_meta($log['user_id'], 'user-membership-level', true) ?: '',
                'status' => 'historical'
            ]);
            
            $count++;
            $existing_keys[$key] = true; // Prevent duplicates in this run
        }
        
        $this->helper->info('RenewalEmailLogPage: Populated historical emails', ['count' => $count]);
        
        return $count;
    }
    
    /**
     * Export sent emails to CSV
     * 
     * @return void
     */
    private function exportEmailsToCsv(): void {
        $emails = $this->operationalData->getSentRenewalEmails();
        
        // Set headers for CSV download
        $filename = 'renewal-emails-export-' . date('Y-m-d-His') . '.csv';
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');
        
        $output = fopen('php://output', 'w');
        
        // CSV header row
        fputcsv($output, [
            'Date Sent',
            'User ID',
            'User Name',
            'Email Address',
            'Email Type',
            'Days Until Renewal',
            'Renewal Date',
            'Membership Level',
            'Status'
        ]);
        
        // Data rows
        foreach ($emails as $email) {
            fputcsv($output, [
                $email['timestamp'] ?? '',
                $email['user_id'] ?? '',
                $email['user_name'] ?? '',
                $email['user_email'] ?? '',
                $email['email_type'] ?? '',
                $email['days_until_renewal'] ?? '',
                $email['renewal_date'] ?? '',
                $email['membership_level'] ?? '',
                $email['status'] ?? 'sent'
            ]);
        }
        
        fclose($output);
    }
    
    /**
     * Render the admin page
     * 
     * @return void
     */
    public function render(): void {
        $this->helper->debug('📧 RenewalEmailLogPage: render() started', [
            'tab' => $_GET['tab'] ?? 'sent_emails',
            'has_action' => !empty($_GET['lgl_action']),
            'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? 'unknown'
        ]);
        
        // Check permissions
        if (!current_user_can('manage_options')) {
            wp_die('Access denied. Administrator privileges required.');
        }
        
        // Handle admin actions (may redirect with message params in URL)
        $this->handleAdminActions();
        
        $current_tab = sanitize_text_field($_GET['tab'] ?? 'sent_emails');
        
        ?>
        <div class="wrap lgl-admin-page">
            <h1>📧 Renewal Email Tracking</h1>
            <p class="description">Track sent renewal reminder emails and view upcoming member renewals.</p>
            
            <?php $this->renderNotices(); ?>
            
            <nav class="nav-tab-wrapper" style="margin-top: 20px;">
                <a href="<?php echo admin_url('admin.php?page=lgl-renewal-log&tab=sent_emails'); ?>" 
                   class="nav-tab <?php echo $current_tab === 'sent_emails' ? 'nav-tab-active' : ''; ?>">
                    📤 Sent Emails
                </a>
                <a href="<?php echo admin_url('admin.php?page=lgl-renewal-log&tab=upcoming'); ?>" 
                   class="nav-tab <?php echo $current_tab === 'upcoming' ? 'nav-tab-active' : ''; ?>">
                    📅 Upcoming Renewals
                </a>
                <a href="<?php echo admin_url('admin.php?page=lgl-renewal-log&tab=summary'); ?>" 
                   class="nav-tab <?php echo $current_tab === 'summary' ? 'nav-tab-active' : ''; ?>">
                    📊 Summary
                </a>
            </nav>
            
            <div class="tab-content" style="margin-top: 20px;">
                <?php
                switch ($current_tab) {
                    case 'upcoming':
                        $this->renderUpcomingRenewals();
                        break;
                    case 'summary':
                        $this->renderSummary();
                        break;
                    default:
                        $this->renderSentEmailsLog();
                        break;
                }
                ?>
            </div>
        </div>
        
        <?php $this->renderStyles(); ?>
        <?php
    }
    
    /**
     * Render sent emails log tab
     * 
     * @return void
     */
    private function renderSentEmailsLog(): void {
        $filter_days = absint($_GET['filter_days'] ?? 30);
        $filter_type = sanitize_text_field($_GET['filter_type'] ?? '');
        $filter_user = absint($_GET['filter_user'] ?? 0);
        
        $filters = ['days_from' => $filter_days];
        if ($filter_type) {
            $filters['email_type'] = $filter_type;
        }
        if ($filter_user) {
            $filters['user_id'] = $filter_user;
        }
        
        $sent_emails = $this->operationalData->getSentRenewalEmails($filters);
        
        ?>
        <div class="lgl-email-log-filters" style="margin-bottom: 20px; padding: 15px; background: #f5f5f5; border-radius: 4px;">
            <form method="get">
                <input type="hidden" name="page" value="lgl-renewal-log">
                <input type="hidden" name="tab" value="sent_emails">
                
                <label><strong>Show last:</strong>
                    <select name="filter_days" onchange="this.form.submit()">
                        <option value="7" <?php selected($filter_days, 7); ?>>7 days</option>
                        <option value="14" <?php selected($filter_days, 14); ?>>14 days</option>
                        <option value="30" <?php selected($filter_days, 30); ?>>30 days</option>
                        <option value="60" <?php selected($filter_days, 60); ?>>60 days</option>
                        <option value="90" <?php selected($filter_days, 90); ?>>90 days</option>
                        <option value="180" <?php selected($filter_days, 180); ?>>6 months</option>
                        <option value="365" <?php selected($filter_days, 365); ?>>1 year</option>
                    </select>
                </label>
                
                <label style="margin-left: 20px;"><strong>Email type:</strong>
                    <select name="filter_type" onchange="this.form.submit()">
                        <option value="">All types</option>
                        <option value="30_day_reminder" <?php selected($filter_type, '30_day_reminder'); ?>>30 Day Reminder</option>
                        <option value="14_day_reminder" <?php selected($filter_type, '14_day_reminder'); ?>>14 Day Reminder</option>
                        <option value="7_day_reminder" <?php selected($filter_type, '7_day_reminder'); ?>>7 Day Reminder</option>
                        <option value="renewal_day" <?php selected($filter_type, 'renewal_day'); ?>>Renewal Day</option>
                        <option value="grace_period_reminder" <?php selected($filter_type, 'grace_period_reminder'); ?>>Grace Period (-7 days)</option>
                        <option value="overdue_reminder" <?php selected($filter_type, 'overdue_reminder'); ?>>Overdue Reminder</option>
                        <option value="deactivation_notice" <?php selected($filter_type, 'deactivation_notice'); ?>>Deactivation Notice</option>
                    </select>
                </label>
                
                <?php if ($filter_user): ?>
                    <span style="margin-left: 20px;">
                        <strong>User:</strong> <?php echo esc_html(get_userdata($filter_user)->display_name ?? 'Unknown'); ?>
                        <a href="<?php echo admin_url('admin.php?page=lgl-renewal-log&tab=sent_emails&filter_days=' . $filter_days); ?>" 
                           class="button button-small">Clear</a>
                    </span>
                <?php endif; ?>
                
                <span style="margin-left: 20px; color: #666;">
                    Showing <strong><?php echo count($sent_emails); ?></strong> email<?php echo count($sent_emails) !== 1 ? 's' : ''; ?>
                </span>
            </form>
        </div>
        
        <?php if (empty($sent_emails)): ?>
            <div class="lgl-empty-state" style="padding: 20px; background: #f0f6fc; border-left: 4px solid #2271b1; border-radius: 4px;">
                <p style="margin: 0 0 10px;">📭 No renewal emails have been logged for the selected filters.</p>
                <p style="margin: 0; color: #666;">Emails will appear here after the renewal cron job runs and sends reminders to members.</p>
            </div>
        <?php else: ?>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th style="width: 150px;">Date Sent</th>
                        <th style="width: 200px;">Recipient</th>
                        <th style="width: 150px;">Email Type</th>
                        <th style="width: 80px;">Days</th>
                        <th style="width: 100px;">Renewal Date</th>
                        <th style="width: 120px;">Membership Level</th>
                        <th style="width: 70px;">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sent_emails as $email): ?>
                        <?php
                        $days = $email['days_until_renewal'] ?? 0;
                        $days_class = $days < 0 ? 'overdue' : ($days <= 7 ? 'urgent' : 'normal');
                        ?>
                        <tr>
                            <td>
                                <span title="<?php echo esc_attr($email['timestamp'] ?? ''); ?>">
                                    <?php echo esc_html($this->formatTimestamp($email['timestamp'] ?? '')); ?>
                                </span>
                            </td>
                            <td>
                                <?php if (!empty($email['user_id'])): ?>
                                    <a href="<?php echo get_edit_user_link($email['user_id']); ?>" title="Edit user">
                                        <strong><?php echo esc_html($email['user_name'] ?? 'Unknown'); ?></strong>
                                    </a>
                                    <br>
                                    <small style="color: #666;">
                                        <?php echo esc_html($email['user_email'] ?? ''); ?>
                                        <a href="<?php echo admin_url('admin.php?page=lgl-renewal-log&tab=sent_emails&filter_user=' . $email['user_id'] . '&filter_days=' . $filter_days); ?>" 
                                           title="Filter by this user" style="text-decoration: none;">🔍</a>
                                    </small>
                                <?php else: ?>
                                    <?php echo esc_html($email['user_name'] ?? 'Unknown'); ?>
                                    <br>
                                    <small style="color: #666;"><?php echo esc_html($email['user_email'] ?? ''); ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="lgl-email-type-badge lgl-type-<?php echo esc_attr($email['email_type'] ?? 'unknown'); ?>">
                                    <?php echo esc_html($this->formatEmailType($email['email_type'] ?? 'unknown')); ?>
                                </span>
                            </td>
                            <td style="text-align: center;">
                                <span class="lgl-days-badge lgl-days-<?php echo $days_class; ?>">
                                    <?php echo $days; ?>
                                </span>
                            </td>
                            <td><?php echo esc_html($email['renewal_date'] ?? 'N/A'); ?></td>
                            <td>
                                <small><?php echo esc_html($email['membership_level'] ?? '-'); ?></small>
                            </td>
                            <td>
                                <span class="lgl-status-badge lgl-status-<?php echo esc_attr($email['status'] ?? 'sent'); ?>">
                                    ✓ <?php echo esc_html(ucfirst($email['status'] ?? 'Sent')); ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            
            <p style="margin-top: 15px; color: #666; font-size: 0.9em;">
                <em>📊 Total logged emails: <?php echo number_format($this->operationalData->getSentRenewalEmailsCount()); ?></em>
                (max: <?php echo number_format(OperationalDataManager::MAX_SENT_RENEWAL_EMAILS); ?>)
            </p>
        <?php endif; ?>
        <?php
    }
    
    /**
     * Render upcoming renewals tab
     * 
     * @return void
     */
    private function renderUpcomingRenewals(): void {
        $range = absint($_GET['range'] ?? 30);
        $members = $this->userManager->getAllUiMembers();
        
        // Filter to members with renewals in the specified range (including grace period)
        $upcoming = array_filter($members, function($m) use ($range) {
            $days = $m['days_until_renewal'] ?? null;
            return $days !== null && $days >= -30 && $days <= $range;
        });
        
        // Sort by days until renewal (soonest/most overdue first)
        usort($upcoming, function($a, $b) {
            return ($a['days_until_renewal'] ?? 999) - ($b['days_until_renewal'] ?? 999);
        });
        
        // Group by status
        $groups = [
            'overdue' => array_filter($upcoming, fn($m) => ($m['days_until_renewal'] ?? 0) < 0),
            'due_soon' => array_filter($upcoming, fn($m) => ($m['days_until_renewal'] ?? 0) >= 0 && ($m['days_until_renewal'] ?? 0) <= 7),
            'this_period' => array_filter($upcoming, fn($m) => ($m['days_until_renewal'] ?? 0) > 7)
        ];
        
        ?>
        <div class="lgl-upcoming-filters" style="margin-bottom: 20px; padding: 15px; background: #f5f5f5; border-radius: 4px;">
            <form method="get">
                <input type="hidden" name="page" value="lgl-renewal-log">
                <input type="hidden" name="tab" value="upcoming">
                
                <label><strong>Show renewals in next:</strong>
                    <select name="range" onchange="this.form.submit()">
                        <option value="7" <?php selected($range, 7); ?>>7 days</option>
                        <option value="14" <?php selected($range, 14); ?>>14 days</option>
                        <option value="30" <?php selected($range, 30); ?>>30 days</option>
                        <option value="60" <?php selected($range, 60); ?>>60 days</option>
                        <option value="90" <?php selected($range, 90); ?>>90 days</option>
                    </select>
                </label>
                
                <span style="margin-left: 20px; color: #666;">
                    Total: <strong><?php echo count($upcoming); ?></strong> member<?php echo count($upcoming) !== 1 ? 's' : ''; ?>
                    (including <?php echo count($groups['overdue']); ?> in grace period)
                </span>
            </form>
        </div>
        
        <!-- Summary Cards -->
        <div class="lgl-summary-cards" style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; margin-bottom: 30px;">
            <div class="lgl-card lgl-card-overdue">
                <h3 style="margin: 0;">⚠️ Overdue</h3>
                <p class="lgl-card-number"><?php echo count($groups['overdue']); ?></p>
                <p class="lgl-card-desc">In grace period (1-30 days past due)</p>
            </div>
            <div class="lgl-card lgl-card-urgent">
                <h3 style="margin: 0;">🔔 Due Soon</h3>
                <p class="lgl-card-number"><?php echo count($groups['due_soon']); ?></p>
                <p class="lgl-card-desc">Within 7 days</p>
            </div>
            <div class="lgl-card lgl-card-normal">
                <h3 style="margin: 0;">📅 This Period</h3>
                <p class="lgl-card-number"><?php echo count($groups['this_period']); ?></p>
                <p class="lgl-card-desc">8-<?php echo $range; ?> days</p>
            </div>
        </div>
        
        <?php if (empty($upcoming)): ?>
            <div class="lgl-empty-state" style="padding: 20px; background: #e8f5e9; border-left: 4px solid #2e7d32; border-radius: 4px;">
                <p style="margin: 0;">🎉 No upcoming renewals in the selected period!</p>
            </div>
        <?php else: ?>
            <table class="wp-list-table widefat fixed striped" id="lgl-upcoming-renewals-table">
                <thead>
                    <tr>
                        <th style="width: 160px;">Member</th>
                        <th style="width: 180px;">Email</th>
                        <th style="width: 90px;">Renewal Date</th>
                        <th style="width: 60px;">Days</th>
                        <th style="width: 90px;">Status</th>
                        <th style="width: 100px;">Subscription</th>
                        <th style="width: 140px;">Last Email Sent</th>
                        <th style="width: 120px;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($upcoming as $member): 
                        $user_emails = $this->operationalData->getSentEmailsForUser($member['user_id']);
                        $last_email = !empty($user_emails) ? $user_emails[0] : null;
                        $days = $member['days_until_renewal'] ?? 0;
                        $days_class = $days < 0 ? 'overdue' : ($days <= 7 ? 'urgent' : 'normal');
                        $email_type_preview = $this->getEmailTypeForDays($days);
                    ?>
                        <tr data-user-id="<?php echo esc_attr($member['user_id']); ?>">
                            <td>
                                <a href="<?php echo get_edit_user_link($member['user_id']); ?>">
                                    <strong><?php echo esc_html($member['first_name'] . ' ' . $member['last_name']); ?></strong>
                                </a>
                            </td>
                            <td>
                                <?php echo esc_html($member['email']); ?>
                                <br>
                                <small>
                                    <a href="<?php echo admin_url('admin.php?page=lgl-renewal-log&tab=sent_emails&filter_user=' . $member['user_id']); ?>" 
                                       style="text-decoration: none;">📧 View all emails</a>
                                </small>
                            </td>
                            <td><?php echo esc_html($member['renewal_date'] ?? 'N/A'); ?></td>
                            <td style="text-align: center;">
                                <span class="lgl-days-badge lgl-days-<?php echo $days_class; ?>">
                                    <?php echo $days; ?>
                                </span>
                            </td>
                            <td>
                                <span class="lgl-status-badge lgl-status-<?php echo esc_attr($member['membership_status']); ?>">
                                    <?php echo esc_html($this->formatMembershipStatus($member['membership_status'] ?? 'unknown')); ?>
                                </span>
                            </td>
                            <td>
                                <small><?php echo esc_html(ucwords(str_replace(['-', '_'], ' ', $member['subscription_status'] ?? 'Unknown'))); ?></small>
                            </td>
                            <td class="lgl-last-email-cell">
                                <?php if ($last_email): ?>
                                    <small>
                                        <strong><?php echo esc_html($this->formatEmailType($last_email['email_type'] ?? '')); ?></strong><br>
                                        <span style="color: #666;"><?php echo esc_html($this->formatTimestamp($last_email['timestamp'] ?? '')); ?></span>
                                    </small>
                                <?php else: ?>
                                    <em style="color: #999;">No emails sent</em>
                                <?php endif; ?>
                            </td>
                            <td class="lgl-actions-cell">
                                <button type="button" 
                                        class="button button-small lgl-send-now-btn"
                                        data-user-id="<?php echo esc_attr($member['user_id']); ?>"
                                        data-user-email="<?php echo esc_attr($member['email']); ?>"
                                        data-user-name="<?php echo esc_attr($member['first_name'] . ' ' . $member['last_name']); ?>"
                                        data-days="<?php echo esc_attr($days); ?>"
                                        data-email-type="<?php echo esc_attr($email_type_preview); ?>"
                                        title="Send <?php echo esc_attr($this->formatEmailType($email_type_preview)); ?> now">
                                    📤 Send Now
                                </button>
                                <div class="lgl-send-status" style="display: none; margin-top: 5px;"></div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            
            <?php // Add the nonce for AJAX requests ?>
            <input type="hidden" id="lgl-send-renewal-nonce" value="<?php echo wp_create_nonce('lgl_send_renewal_email'); ?>">
            
        <?php endif; ?>
        
        <?php $this->renderSendNowScript(); ?>
        <?php
    }
    
    /**
     * Render summary tab
     * 
     * @return void
     */
    private function renderSummary(): void {
        $summary_30 = $this->operationalData->getSentRenewalEmailsSummary(30);
        $summary_90 = $this->operationalData->getSentRenewalEmailsSummary(90);
        $member_stats = $this->userManager->getMembershipStatistics();
        
        ?>
        <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 30px;">
            <!-- Email Activity (Last 30 Days) -->
            <div class="lgl-summary-section">
                <h2>📤 Email Activity (Last 30 Days)</h2>
                
                <div class="lgl-summary-cards" style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; margin-bottom: 20px;">
                    <div class="lgl-card lgl-card-info">
                        <h4 style="margin: 0;">Total Emails Sent</h4>
                        <p class="lgl-card-number"><?php echo $summary_30['total']; ?></p>
                    </div>
                    <div class="lgl-card lgl-card-info">
                        <h4 style="margin: 0;">Unique Members</h4>
                        <p class="lgl-card-number"><?php echo $summary_30['unique_user_count']; ?></p>
                    </div>
                </div>
                
                <?php if (!empty($summary_30['by_type'])): ?>
                    <h4>By Email Type</h4>
                    <table class="widefat striped" style="margin-bottom: 20px;">
                        <thead>
                            <tr>
                                <th>Type</th>
                                <th style="text-align: right;">Count</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($summary_30['by_type'] as $type => $count): ?>
                                <tr>
                                    <td>
                                        <span class="lgl-email-type-badge lgl-type-<?php echo esc_attr($type); ?>">
                                            <?php echo esc_html($this->formatEmailType($type)); ?>
                                        </span>
                                    </td>
                                    <td style="text-align: right;"><strong><?php echo $count; ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p><em>No emails sent in the last 30 days.</em></p>
                <?php endif; ?>
            </div>
            
            <!-- Membership Overview -->
            <div class="lgl-summary-section">
                <h2>👥 Membership Overview</h2>
                
                <div class="lgl-summary-cards" style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; margin-bottom: 20px;">
                    <div class="lgl-card lgl-card-info">
                        <h4 style="margin: 0;">Total Members</h4>
                        <p class="lgl-card-number"><?php echo $member_stats['total_members']; ?></p>
                    </div>
                    <div class="lgl-card lgl-card-info">
                        <h4 style="margin: 0;">90-Day Emails</h4>
                        <p class="lgl-card-number"><?php echo $summary_90['total']; ?></p>
                    </div>
                </div>
                
                <h4>By Renewal Status</h4>
                <table class="widefat striped" style="margin-bottom: 20px;">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th style="text-align: right;">Count</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($member_stats['by_status'] as $status => $count): ?>
                            <tr>
                                <td>
                                    <span class="lgl-status-badge lgl-status-<?php echo esc_attr($status); ?>">
                                        <?php echo esc_html($this->formatMembershipStatus($status)); ?>
                                    </span>
                                </td>
                                <td style="text-align: right;"><strong><?php echo $count; ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                
                <h4>By Role</h4>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th>Role</th>
                            <th style="text-align: right;">Count</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($member_stats['by_role'] as $role => $count): ?>
                            <tr>
                                <td><?php echo esc_html(ucwords(str_replace('_', ' ', $role))); ?></td>
                                <td style="text-align: right;"><strong><?php echo $count; ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        
        <!-- Storage Info & Admin Actions -->
        <div style="margin-top: 30px; padding: 20px; background: #f9f9f9; border-radius: 4px; border: 1px solid #ddd;">
            <h4 style="margin-top: 0;">💾 Storage & Actions</h4>
            <p>
                <strong>Total emails logged:</strong> <?php echo number_format($this->operationalData->getSentRenewalEmailsCount()); ?> / <?php echo number_format(OperationalDataManager::MAX_SENT_RENEWAL_EMAILS); ?>
                <br>
                <small style="color: #666;">Oldest emails are automatically removed when the limit is reached.</small>
            </p>
            
            <div style="display: flex; gap: 20px; margin-top: 20px; flex-wrap: wrap;">
                <!-- Export to CSV -->
                <div>
                    <a href="<?php echo wp_nonce_url(admin_url('admin.php?page=lgl-renewal-log&tab=summary&action=export_csv'), 'lgl_export_emails'); ?>" 
                       class="button button-primary">
                        📥 Export to CSV
                    </a>
                    <p style="margin: 5px 0 0; font-size: 0.85em; color: #666;">Download all logged emails as CSV</p>
                </div>
                
                <!-- Clear Old Logs -->
                <div>
                    <form method="post" style="display: inline;">
                        <?php wp_nonce_field('lgl_renewal_log_actions'); ?>
                        <select name="days_to_keep" style="vertical-align: middle;">
                            <option value="30">Keep last 30 days</option>
                            <option value="60">Keep last 60 days</option>
                            <option value="90" selected>Keep last 90 days</option>
                            <option value="180">Keep last 6 months</option>
                        </select>
                        <button type="submit" name="lgl_clear_old_emails" class="button button-secondary" 
                                onclick="return confirm('This will permanently delete old email log entries. Continue?');">
                            🗑️ Clear Old Logs
                        </button>
                    </form>
                    <p style="margin: 5px 0 0; font-size: 0.85em; color: #666;">Remove entries older than selected period</p>
                </div>
                
                <!-- Populate Historical Data -->
                <div>
                    <form method="post" style="display: inline;">
                        <?php wp_nonce_field('lgl_renewal_log_actions'); ?>
                        <button type="submit" name="lgl_populate_historical" class="button button-secondary"
                                onclick="return confirm('This will scan membership status logs and create email records for historical activity. Continue?');">
                            📜 Populate Historical
                        </button>
                    </form>
                    <p style="margin: 5px 0 0; font-size: 0.85em; color: #666;">Import past activity from membership logs</p>
                </div>
            </div>
        </div>
        <?php
    }
    
    /**
     * Format timestamp for display
     * 
     * @param string $timestamp MySQL timestamp
     * @return string Formatted date/time
     */
    private function formatTimestamp(string $timestamp): string {
        if (empty($timestamp)) {
            return 'N/A';
        }
        
        $time = strtotime($timestamp);
        if ($time === false) {
            return $timestamp;
        }
        
        // If today, show time only
        if (date('Y-m-d', $time) === date('Y-m-d')) {
            return 'Today ' . date('g:i a', $time);
        }
        
        // If yesterday
        if (date('Y-m-d', $time) === date('Y-m-d', strtotime('-1 day'))) {
            return 'Yesterday ' . date('g:i a', $time);
        }
        
        // If within the last week
        if ($time > strtotime('-7 days')) {
            return date('D M j, g:i a', $time);
        }
        
        // Default format
        return date('M j, Y g:i a', $time);
    }
    
    /**
     * Format email type for display
     * 
     * @param string $type Email type key
     * @return string Formatted type name
     */
    private function formatEmailType(string $type): string {
        $types = [
            '30_day_reminder' => '30 Day',
            '14_day_reminder' => '14 Day',
            '7_day_reminder' => '7 Day',
            'renewal_day' => 'Renewal Day',
            'grace_period_reminder' => 'Grace Period',
            'overdue_reminder' => 'Overdue',
            'deactivation_notice' => 'Deactivation',
            'renewal_reminder' => 'Reminder',
            'unknown' => 'Unknown'
        ];
        
        return $types[$type] ?? ucwords(str_replace('_', ' ', $type));
    }
    
    /**
     * Format membership status for display
     * 
     * @param string $status Membership status
     * @return string Formatted status
     */
    private function formatMembershipStatus(string $status): string {
        $statuses = [
            'current' => 'Current',
            'due_soon' => 'Due Soon',
            'due_this_month' => 'Due This Month',
            'overdue' => 'Overdue',
            'expired' => 'Expired',
            'unknown' => 'Unknown'
        ];
        
        return $statuses[$status] ?? ucwords(str_replace('_', ' ', $status));
    }
    
    /**
     * Render JavaScript for Send Now functionality
     * 
     * @return void
     */
    private function renderSendNowScript(): void {
        ?>
        <script type="text/javascript">
        (function($) {
            'use strict';
            
            $(document).ready(function() {
                // Handle Send Now button clicks
                $('.lgl-send-now-btn').on('click', function(e) {
                    e.preventDefault();
                    
                    var $btn = $(this);
                    var $row = $btn.closest('tr');
                    var $statusDiv = $btn.siblings('.lgl-send-status');
                    var userId = $btn.data('user-id');
                    var userEmail = $btn.data('user-email');
                    var userName = $btn.data('user-name');
                    var days = $btn.data('days');
                    var emailType = $btn.data('email-type');
                    
                    // Confirm before sending
                    var typeLabel = emailType.replace(/_/g, ' ').replace(/\b\w/g, function(l) { return l.toUpperCase(); });
                    if (!confirm('Send "' + typeLabel + '" email to ' + userName + ' (' + userEmail + ')?\n\nThis will immediately send a renewal reminder email.')) {
                        return;
                    }
                    
                    // Disable button and show loading
                    $btn.prop('disabled', true).text('⏳ Sending...');
                    $statusDiv.hide().removeClass('lgl-status-success lgl-status-error');
                    
                    // Create form data
                    var formData = new FormData();
                    formData.append('action', 'lgl_send_renewal_now');
                    formData.append('lgl_send_renewal_now', '1');
                    formData.append('user_id', userId);
                    formData.append('_wpnonce', $('#lgl-send-renewal-nonce').val());
                    
                    // Send AJAX request
                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'lgl_send_renewal_now',
                            lgl_send_renewal_now: '1',
                            user_id: userId,
                            _wpnonce: $('#lgl-send-renewal-nonce').val()
                        },
                        success: function(response) {
                            if (response.success) {
                                $btn.text('✅ Sent!').addClass('button-primary');
                                $statusDiv
                                    .addClass('lgl-status-success')
                                    .html('<small>' + response.data.message + '</small>')
                                    .show();
                                
                                // Update the "Last Email Sent" cell
                                var $lastEmailCell = $row.find('.lgl-last-email-cell');
                                $lastEmailCell.html(
                                    '<small>' +
                                        '<strong>' + typeLabel + '</strong><br>' +
                                        '<span style="color: #666;">Just now</span>' +
                                    '</small>'
                                );
                                
                                // Reset button after 3 seconds
                                setTimeout(function() {
                                    $btn.text('📤 Send Now').removeClass('button-primary').prop('disabled', false);
                                }, 3000);
                            } else {
                                $btn.text('❌ Failed').addClass('button-link-delete');
                                $statusDiv
                                    .addClass('lgl-status-error')
                                    .html('<small>' + (response.data ? response.data.message : 'Unknown error') + '</small>')
                                    .show();
                                
                                // Reset button after 3 seconds
                                setTimeout(function() {
                                    $btn.text('📤 Send Now').removeClass('button-link-delete').prop('disabled', false);
                                }, 3000);
                            }
                        },
                        error: function(xhr, status, error) {
                            $btn.text('❌ Error').addClass('button-link-delete');
                            $statusDiv
                                .addClass('lgl-status-error')
                                .html('<small>Network error: ' + error + '</small>')
                                .show();
                            
                            setTimeout(function() {
                                $btn.text('📤 Send Now').removeClass('button-link-delete').prop('disabled', false);
                            }, 3000);
                        }
                    });
                });
            });
        })(jQuery);
        </script>
        <style>
            .lgl-send-now-btn {
                white-space: nowrap;
            }
            .lgl-send-status {
                font-size: 11px;
                padding: 3px 6px;
                border-radius: 3px;
            }
            .lgl-status-success {
                background: #d4edda;
                color: #155724;
            }
            .lgl-status-error {
                background: #f8d7da;
                color: #721c24;
            }
            .lgl-actions-cell {
                vertical-align: middle;
            }
        </style>
        <?php
    }
    
    /**
     * Render CSS styles for the page
     * 
     * @return void
     */
    private function renderStyles(): void {
        ?>
        <style>
            /* Card Styles */
            .lgl-card {
                padding: 20px;
                border-radius: 8px;
                border-left: 4px solid #2271b1;
                background: #f0f6fc;
            }
            .lgl-card h3, .lgl-card h4 { margin-bottom: 5px; }
            .lgl-card-number {
                font-size: 2em;
                font-weight: bold;
                margin: 10px 0;
                color: #1d2327;
            }
            .lgl-card-desc {
                margin: 0;
                color: #666;
                font-size: 0.9em;
            }
            
            /* Card variations */
            .lgl-card-overdue {
                background: #ffebee;
                border-color: #c62828;
            }
            .lgl-card-overdue h3 { color: #c62828; }
            .lgl-card-overdue .lgl-card-number { color: #c62828; }
            
            .lgl-card-urgent {
                background: #fff3e0;
                border-color: #e65100;
            }
            .lgl-card-urgent h3 { color: #e65100; }
            .lgl-card-urgent .lgl-card-number { color: #e65100; }
            
            .lgl-card-normal {
                background: #e3f2fd;
                border-color: #1565c0;
            }
            .lgl-card-normal h3 { color: #1565c0; }
            .lgl-card-normal .lgl-card-number { color: #1565c0; }
            
            .lgl-card-info {
                background: #f5f5f5;
                border-color: #666;
            }
            
            /* Badge Styles */
            .lgl-email-type-badge, .lgl-days-badge, .lgl-status-badge {
                display: inline-block;
                padding: 3px 8px;
                border-radius: 3px;
                font-size: 12px;
                font-weight: 600;
            }
            
            /* Email type badges */
            .lgl-type-30_day_reminder { background: #e3f2fd; color: #1565c0; }
            .lgl-type-14_day_reminder { background: #fff8e1; color: #ff8f00; }
            .lgl-type-7_day_reminder { background: #fff3e0; color: #e65100; }
            .lgl-type-renewal_day { background: #f3e5f5; color: #7b1fa2; }
            .lgl-type-grace_period_reminder { background: #ffebee; color: #c62828; }
            .lgl-type-overdue_reminder { background: #ffcdd2; color: #b71c1c; }
            .lgl-type-deactivation_notice { background: #ffcdd2; color: #b71c1c; }
            .lgl-type-renewal_reminder { background: #e8f5e9; color: #2e7d32; }
            .lgl-type-unknown { background: #f5f5f5; color: #666; }
            
            /* Days badges */
            .lgl-days-normal { background: #e8f5e9; color: #2e7d32; }
            .lgl-days-urgent { background: #fff3e0; color: #e65100; }
            .lgl-days-overdue { background: #ffebee; color: #c62828; }
            
            /* Status badges */
            .lgl-status-sent { background: #e8f5e9; color: #2e7d32; }
            .lgl-status-current { background: #e8f5e9; color: #2e7d32; }
            .lgl-status-due_soon { background: #fff3e0; color: #e65100; }
            .lgl-status-due_this_month { background: #e3f2fd; color: #1565c0; }
            .lgl-status-overdue { background: #ffebee; color: #c62828; }
            .lgl-status-expired { background: #ffcdd2; color: #b71c1c; }
            
            /* Summary section */
            .lgl-summary-section {
                background: #fff;
                padding: 20px;
                border: 1px solid #ddd;
                border-radius: 8px;
            }
            .lgl-summary-section h2 {
                margin-top: 0;
                padding-bottom: 10px;
                border-bottom: 2px solid #2271b1;
            }
        </style>
        <?php
    }
}
