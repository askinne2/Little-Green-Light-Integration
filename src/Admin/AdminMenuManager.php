<?php
/**
 * Admin Menu Manager
 * 
 * MODERNIZED: Uses component system, no inline HTML/CSS/JS
 * 
 * @package UpstateInternational\LGL
 * @since 2.1.0
 */

namespace UpstateInternational\LGL\Admin;

use UpstateInternational\LGL\LGL\Helper;
use UpstateInternational\LGL\LGL\ApiSettings;
use UpstateInternational\LGL\Admin\DebugLogPage;

/**
 * AdminMenuManager Class
 * 
 * Manages the unified LGL admin interface with modern component architecture
 */
class AdminMenuManager {
    
    /**
     * Helper service
     * 
     * @var Helper
     */
    private Helper $helper;
    
    /**
     * API Settings service
     * 
     * @var ApiSettings
     */
    private ApiSettings $apiSettings;
    
    /**
     * Menu slug
     */
    const MAIN_MENU_SLUG = 'lgl-integration';
    
    /**
     * Settings Handler service
     * 
     * @var SettingsHandler
     */
    private SettingsHandler $settingsHandler;

    /**
     * Sync log page renderer
     *
     * @var SyncLogPage
     */
    private SyncLogPage $syncLogPage;
    
    /**
     * Debug log page renderer
     *
     * @var DebugLogPage
     */
    private ?DebugLogPage $debugLogPage = null;
    
    /**
     * Settings Manager service (lazy-loaded to avoid circular dependency)
     * 
     * @var SettingsManager|null
     */
    private ?SettingsManager $settingsManager = null;
    
    /**
     * Renewal Settings Page
     * 
     * @var RenewalSettingsPage|null
     */
    private ?RenewalSettingsPage $renewalSettingsPage = null;
    
    /**
     * Testing Tools Page
     * 
     * @var TestingToolsPage|null
     */
    private ?TestingToolsPage $testingToolsPage = null;
    
    /**
     * Email Blocking Settings Page
     * 
     * @var EmailBlockingSettingsPage|null
     */
    private ?EmailBlockingSettingsPage $emailBlockingPage = null;
    
    /**
     * Order Email Settings Page
     * 
     * @var OrderEmailSettingsPage|null
     */
    private ?OrderEmailSettingsPage $orderEmailSettingsPage = null;
    
    /**
     * Constructor
     * 
     * @param Helper $helper Helper service
     * @param ApiSettings $apiSettings API settings service
     * @param SettingsHandler $settingsHandler Settings handler service
     * @param SyncLogPage $syncLogPage Sync log page renderer
     * @param RenewalSettingsPage|null $renewalSettingsPage Renewal settings page (optional)
     * @param TestingToolsPage|null $testingToolsPage Testing tools page (optional)
     * @param EmailBlockingSettingsPage|null $emailBlockingPage Email blocking page (optional)
     * @param OrderEmailSettingsPage|null $orderEmailSettingsPage Order email settings page (optional)
     */
    public function __construct(
        Helper $helper,
        ApiSettings $apiSettings,
        SettingsHandler $settingsHandler,
        SyncLogPage $syncLogPage,
        ?RenewalSettingsPage $renewalSettingsPage = null,
        ?TestingToolsPage $testingToolsPage = null,
        ?EmailBlockingSettingsPage $emailBlockingPage = null,
        ?OrderEmailSettingsPage $orderEmailSettingsPage = null
    ) {
        $this->helper = $helper;
        $this->apiSettings = $apiSettings;
        $this->settingsHandler = $settingsHandler;
        $this->syncLogPage = $syncLogPage;
        $this->renewalSettingsPage = $renewalSettingsPage;
        $this->testingToolsPage = $testingToolsPage;
        $this->emailBlockingPage = $emailBlockingPage;
        $this->orderEmailSettingsPage = $orderEmailSettingsPage;
    }
    
    /**
     * Set debug log page
     * 
     * @param DebugLogPage $debugLogPage Debug log page renderer
     */
    public function setDebugLogPage(DebugLogPage $debugLogPage): void {
        $this->debugLogPage = $debugLogPage;
    }
    
    /**
     * Initialize admin menus
     */
    public function initialize(): void {
        add_action('admin_menu', [$this, 'registerMenus']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('admin_post_lgl_populate_historical_stats', [$this, 'handlePopulateHistoricalStats']);
        
        // AJAX handler for sending renewal emails on-demand
        add_action('wp_ajax_lgl_send_renewal_now', [$this, 'handleSendRenewalNowAjax']);
    }
    
    /**
     * Handle AJAX request to send renewal email immediately
     * 
     * Delegates to RenewalEmailLogPage for actual processing
     * 
     * @return void
     */
    public function handleSendRenewalNowAjax(): void {
        // Verify nonce
        if (!check_ajax_referer('lgl_send_renewal_email', '_wpnonce', false)) {
            wp_send_json_error(['message' => 'Security check failed']);
            return;
        }
        
        // Verify user can manage options
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
            return;
        }
        
        $user_id = absint($_POST['user_id'] ?? 0);
        if (!$user_id) {
            wp_send_json_error(['message' => 'Invalid user ID']);
            return;
        }
        
        try {
            $container = \UpstateInternational\LGL\Core\ServiceContainer::getInstance();
            
            // Create RenewalEmailLogPage instance to handle the send
            $page = new RenewalEmailLogPage(
                $this->helper,
                $container->get('admin.operational_data'),
                $container->get('memberships.user_manager')
            );
            
            // Use reflection to call the private method (or make it public)
            $result = $this->sendRenewalEmailForUser($user_id, $container);
            
            if ($result['success']) {
                wp_send_json_success($result);
            } else {
                wp_send_json_error($result);
            }
            
        } catch (\Exception $e) {
            $this->helper->error('AJAX send renewal email failed', ['error' => $e->getMessage()]);
            wp_send_json_error(['message' => 'Error: ' . $e->getMessage()]);
        }
    }
    
    /**
     * Send renewal email for a specific user
     * 
     * Includes rate limiting to prevent accidental email spam.
     * 
     * @param int $user_id WordPress user ID
     * @param mixed $container Service container
     * @return array Result with success status and message
     */
    private function sendRenewalEmailForUser(int $user_id, $container): array {
        $this->helper->info('📧 AdminMenuManager: sendRenewalEmailForUser() called', ['user_id' => $user_id]);
        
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
            return ['success' => false, 'message' => 'User not found'];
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
        
        // Get user details
        $first_name = get_user_meta($user_id, 'first_name', true) ?: $user->display_name;
        $last_name = get_user_meta($user_id, 'last_name', true) ?: '';
        $membership_level = get_user_meta($user_id, 'user-membership-level', true) ?: '';
        
        // Get the mailer
        $mailer = $container->get('memberships.notification_mailer');
        
        // Prepare additional data
        $additional_data = [
            'user_id' => $user_id,
            'last_name' => $last_name,
            'renewal_date' => $renewal->format('Y-m-d'),
            'membership_level' => $membership_level,
            'manual_send' => true
        ];
        
        // Send the email
        $sent = $mailer->sendRenewalNotification(
            $user->user_email,
            $first_name,
            $days_until_renewal,
            $additional_data
        );
        
        if ($sent) {
            $email_type = $this->getEmailTypeForDaysInternal($days_until_renewal);
            $this->helper->info('📧 AdminMenuManager: Manual email sent successfully', [
                'user_id' => $user_id,
                'email' => $user->user_email,
                'days' => $days_until_renewal
            ]);
            
            // Set rate limit transient (5 minute cooldown per user)
            set_transient($rate_limit_key, time(), 5 * MINUTE_IN_SECONDS);
            
            return [
                'success' => true,
                'message' => sprintf('✅ Sent "%s" email to %s', $this->formatEmailTypeInternal($email_type), $user->user_email),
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
    }
    
    /**
     * Get email type label for days until renewal (internal helper)
     */
    private function getEmailTypeForDaysInternal(int $days): string {
        if ($days >= 30) return '30_day_reminder';
        if ($days >= 14) return '14_day_reminder';
        if ($days >= 7) return '7_day_reminder';
        if ($days >= 0) return 'renewal_day';
        if ($days >= -7) return 'grace_period_reminder';
        if ($days >= -30) return 'overdue_reminder';
        return 'deactivation_notice';
    }
    
    /**
     * Format email type for display (internal helper)
     */
    private function formatEmailTypeInternal(string $type): string {
        $labels = [
            '30_day_reminder' => '30-Day Reminder',
            '14_day_reminder' => '14-Day Reminder',
            '7_day_reminder' => '7-Day Reminder',
            'renewal_day' => 'Renewal Day',
            'grace_period_reminder' => 'Grace Period (-7 days)',
            'overdue_reminder' => 'Overdue Reminder',
            'deactivation_notice' => 'Deactivation Notice',
            'renewal_reminder' => 'Renewal Reminder'
        ];
        return $labels[$type] ?? ucwords(str_replace('_', ' ', $type));
    }
    
    /**
     * Register admin menus
     */
    public function registerMenus(): void {
        // Main LGL Integration menu
        add_menu_page(
            'LGL Integration',
            'LGL Integration',
            'manage_options',
            self::MAIN_MENU_SLUG,
            [$this, 'renderDashboard'],
            'dashicons-networking',
            30
        );
        
        // Dashboard (same as main menu)
        add_submenu_page(
            self::MAIN_MENU_SLUG,
            'LGL Dashboard',
            'Dashboard',
            'manage_options',
            self::MAIN_MENU_SLUG,
            [$this, 'renderDashboard']
        );
        
        // Settings
        add_submenu_page(
            self::MAIN_MENU_SLUG,
            'LGL Settings',
            'Settings',
            'manage_options',
            'lgl-settings',
            [$this, 'renderSettings']
        );
        
        // Renewal Settings
        if ($this->renewalSettingsPage) {
            add_submenu_page(
                self::MAIN_MENU_SLUG,
                'Renewal Emails',
                'Renewal Emails',
                'manage_options',
                'lgl-renewal-settings',
                [$this->renewalSettingsPage, 'render']
            );
        }
        
        // Testing Tools
        if ($this->testingToolsPage) {
            add_submenu_page(
                self::MAIN_MENU_SLUG,
                'Rewnewal Testing',
                'Rewnewal Testing',
                'manage_options',
                'lgl-test-renewals',
                [$this->testingToolsPage, 'render']
            );
        }
        
        // DISABLED: Email Blocking Settings - Email blocking now handled by WPSMTP Pro plugin
        // Configure email blocking via: WordPress Admin → WP Mail SMTP → Settings → Email Controls
        /*
        if ($this->emailBlockingPage) {
            add_submenu_page(
                self::MAIN_MENU_SLUG,
                'Email Blocking',
                'Email Blocking',
                'manage_options',
                'lgl-email-blocking',
                [$this->emailBlockingPage, 'render']
            );
        }
        */
        
        // Order Email Templates
        if ($this->orderEmailSettingsPage) {
            add_submenu_page(
                self::MAIN_MENU_SLUG,
                'Order Email Templates',
                'Order Email Templates',
                'manage_options',
                'lgl-order-email-settings',
                [$this->orderEmailSettingsPage, 'render']
            );
        }
        
        // Renewal Email Log
        add_submenu_page(
            self::MAIN_MENU_SLUG,
            'Renewal Email Log',
            'Renewal Email Log',
            'manage_options',
            'lgl-renewal-log',
            [$this, 'renderRenewalEmailLog']
        );
        
        // Testing Suite
        add_submenu_page(
            self::MAIN_MENU_SLUG,
            'LGL Testing Suite',
            'Testing Suite',
            'manage_options',
            'lgl-testing',
            [$this, 'renderTesting']
        );

        // Sync Log
        add_submenu_page(
            self::MAIN_MENU_SLUG,
            'LGL Sync Log',
            'Sync Log',
            'manage_options',
            'lgl-sync-log',
            [$this, 'renderSyncLog']
        );

        // Debug Log
        if ($this->debugLogPage) {
            add_submenu_page(
                self::MAIN_MENU_SLUG,
                'Debug Log',
                'Debug Log',
                'manage_options',
                'lgl-debug-log',
                [$this, 'renderDebugLog']
            );
        }

        // Subscription Management
        if (class_exists('WC_Subscriptions')) {
            add_submenu_page(
                self::MAIN_MENU_SLUG,
                'Subscription Management',
                'Subscription Management',
                'manage_options',
                'lgl-subscription-management',
                [$this, 'renderSubscriptionManagement']
            );
        }
    }
    
    /**
     * Enqueue admin assets (delegated to AssetManager)
     */
    public function enqueueAssets($hook): void {
        // AssetManager handles all asset loading automatically
        // This method kept for backward compatibility
    }
    
    /**
     * Render dashboard page - MODERNIZED
     */
    public function renderDashboard(): void {
        $settingsManager = $this->getSettingsManager();
        
        // Show success/error messages
        if (isset($_GET['stats_populated']) && sanitize_text_field($_GET['stats_populated']) === '1') {
            $constituents = isset($_GET['constituents']) ? absint($_GET['constituents']) : 0;
            $memberships = isset($_GET['memberships']) ? absint($_GET['memberships']) : 0;
            $payments = isset($_GET['payments']) ? absint($_GET['payments']) : 0;
            echo '<div class="notice notice-success is-dismissible"><p>';
            echo '✅ Historical statistics populated successfully! ';
            echo sprintf('Found %d constituents, %d memberships, and %d payments.', 
                number_format($constituents), 
                number_format($memberships), 
                number_format($payments)
            );
            echo '</p></div>';
        }
        
        if (isset($_GET['stats_error']) && sanitize_text_field($_GET['stats_error']) === '1') {
            echo '<div class="notice notice-error is-dismissible"><p>';
            echo '❌ Failed to populate historical statistics. Check debug logs for details.';
            echo '</p></div>';
        }
        
        // Build dashboard content with components
        $content = '<div class="lgl-dashboard-grid">';
        
        // System Status Card
        $content .= lgl_partial('components/card', [
            'title' => 'System Status',
            'icon' => '📊',
            'content' => lgl_partial('partials/system-status', [
                'settingsManager' => $settingsManager
            ])
        ]);
        
        // Quick Actions Card
        $quickActions = '<div class="lgl-quick-actions">';
        $quickActions .= lgl_partial('components/button', [
            'text' => '⚙️ Configure Settings',
            'type' => 'primary',
            'href' => admin_url('admin.php?page=lgl-settings')
        ]);
        $quickActions .= lgl_partial('components/button', [
            'text' => '🧪 Run Tests',
            'type' => 'secondary',
            'href' => admin_url('admin.php?page=lgl-testing')
        ]);
        $quickActions .= lgl_partial('components/button', [
            'text' => '🔌 Test Connection',
            'type' => 'secondary',
            'attrs' => ['id' => 'lgl-test-connection-btn', 'data-nonce' => wp_create_nonce('lgl_admin_nonce')]
        ]);
        $quickActions .= '<div id="lgl-connection-result" class="lgl-connection-result" style="display:none; margin-top:15px;"></div>';
        $quickActions .= '</div>';
        
        $content .= lgl_partial('components/card', [
            'title' => 'Quick Actions',
            'icon' => '🚀',
            'content' => $quickActions
        ]);
        
        // Statistics Card
        $stats_content = lgl_partial('partials/statistics', ['helper' => $this->helper]);
        
        // Add button to populate historical statistics
        $stats_content .= '<div style="margin-top: 15px; padding-top: 15px; border-top: 1px solid #ddd;">';
        $stats_content .= '<form method="post" action="' . admin_url('admin-post.php') . '" style="display: inline;">';
        $stats_content .= wp_nonce_field('lgl_populate_stats', '_wpnonce', true, false);
        $stats_content .= '<input type="hidden" name="action" value="lgl_populate_historical_stats">';
        $stats_content .= '<button type="submit" class="button button-secondary" onclick="return confirm(\'This will recalculate statistics from all historical orders. Continue?\');">';
        $stats_content .= '📊 Populate Historical Statistics';
        $stats_content .= '</button>';
        $stats_content .= '</form>';
        $stats_content .= '<p style="margin-top: 10px; font-size: 0.9em; color: #666;"><em>Recalculate statistics from all synced orders</em></p>';
        $stats_content .= '</div>';
        
        $content .= lgl_partial('components/card', [
            'title' => 'Statistics',
            'icon' => '📊',
            'content' => $stats_content
        ]);
        
        // Recent Activity Card
        $recentActivity = $this->getRecentActivity();
        $content .= lgl_partial('components/card', [
            'title' => 'Recent Activity',
            'icon' => '📈',
            'content' => $recentActivity
        ]);
        
        $content .= '</div>';
        
        // Architecture Status (full width)
        $content .= lgl_partial('components/card', [
            'title' => 'Architecture Status',
            'icon' => '🏗️',
            'content' => $this->getArchitectureStatus(),
            'class' => 'lgl-full-width'
        ]);
        
        // Render complete page
        lgl_render_view('layouts/admin-page', [
            'title' => 'LGL Integration Dashboard',
            'description' => 'Monitor your system status and access all LGL functionality.',
            'content' => $content
        ]);
    }
    
    /**
     * Render settings page - MODERNIZED
     */
    public function renderSettings(): void {
        $settings = $this->settingsHandler->getSettings();
        $nonce = wp_create_nonce('lgl_admin_nonce');
        
        // Build settings tabs
        $tabs = [
            'api' => 'API Configuration',
            'memberships' => 'LGL Sync Data',
            'advanced' => 'Advanced Settings'
        ];
        
        $content = '<div class="lgl-settings-page">';
        
        // Tab Navigation
        $content .= '<h2 class="nav-tab-wrapper">';
        foreach ($tabs as $key => $label) {
            $active = ($key === 'api') ? 'nav-tab-active' : '';
            $content .= sprintf(
                '<a href="#" class="nav-tab %s" data-tab="lgl-tab-%s">%s</a>',
                $active,
                esc_attr($key),
                esc_html($label)
            );
        }
        $content .= '</h2>';
        
        // API Configuration Tab
        $content .= '<div id="lgl-tab-api" class="lgl-tab-content">';
        $content .= $this->renderApiSettingsForm($settings, $nonce);
        $content .= '</div>';
        
        // LGL Sync Data Tab (formerly Membership Levels)
        $content .= '<div id="lgl-tab-memberships" class="lgl-tab-content" style="display:none;">';
        $content .= $this->renderSyncDataForm($settings, $nonce);
        $content .= '</div>';
        
        // Advanced Settings Tab
        $content .= '<div id="lgl-tab-advanced" class="lgl-tab-content" style="display:none;">';
        $content .= $this->renderAdvancedSettingsForm($settings, $nonce);
        $content .= '</div>';
        
        $content .= '</div>';
        
        lgl_render_view('layouts/admin-page', [
            'title' => 'LGL Settings',
            'description' => 'Configure your Little Green Light API integration.',
            'content' => $content
        ]);
    }
    
    /**
     * Render testing page - COMPREHENSIVE SUITE
     */
    public function renderTesting(): void {
        $nonce = wp_create_nonce('lgl_admin_nonce');
        $testUserId = 1955; // Default test user
        
        $content = '<div class="lgl-testing-grid">';
        
        // Connection Test Card
        $content .= $this->renderTestCard(
            'connection',
            '🔌 Connection Test',
            'Test API connectivity and authentication',
            $nonce
        );
        
        // Add Constituent Test Card
        $content .= $this->renderTestCard(
            'add_constituent',
            '➕ Add Constituent',
            'Create new constituent from user ' . $testUserId,
            $nonce,
            ['wordpress_user_id' => $testUserId]
        );
        
        // Update Constituent Test Card
        $content .= $this->renderTestCard(
            'update_constituent',
            '✏️ Update Constituent',
            'Update existing constituent data for user ' . $testUserId,
            $nonce,
            ['wordpress_user_id' => $testUserId]
        );
        
        // Add Membership Test Card
        $content .= $this->renderTestCard(
            'add_membership',
            '🎫 Add Membership',
            'Add membership to constituent (variation 68386)',
            $nonce,
            ['wordpress_user_id' => $testUserId, 'variation_product_id' => 68386]
        );
        
        // Update Membership Test Card
        $content .= $this->renderTestCard(
            'update_membership',
            '🔄 Update Membership',
            'Update membership details for user ' . $testUserId,
            $nonce,
            ['wordpress_user_id' => $testUserId]
        );
        
        // Event Registration Test Card
        $content .= $this->renderTestCard(
            'event_registration',
            '📅 Event Registration',
            'Test event registration flow (variation 83556)',
            $nonce,
            ['wordpress_user_id' => $testUserId, 'variation_product_id' => 83556]
        );
        
        // Class Registration Test Card
        $content .= $this->renderTestCard(
            'class_registration',
            '📚 Class Registration',
            'Test class registration (product 86825)',
            $nonce,
            ['wordpress_user_id' => $testUserId, 'class_product_id' => 86825]
        );
        
        // DISABLED: Email Blocking Test - Email blocking now handled by WPSMTP Pro
        // Configure email blocking via: WordPress Admin → WP Mail SMTP → Settings → Email Controls
        /*
        // Email Blocking Test Card
        $content .= $this->renderTestCard(
            'email-blocking',
            '📧 Email Blocking Test',
            'Test different email blocking levels (all, woocommerce_allowed, cron_only)',
            $nonce
        );
        */
        
        // Add Family Member Test Card
        $content .= $this->renderTestCard(
            'add_family_member',
            '👨‍👩‍👧 Add Family Member',
            'Add test family member: Andy Skinner (andrew+1@hispanicalliancesc.com)',
            $nonce
        );
        
        // Remove Family Member Test Card
        $content .= $this->renderTestCard(
            'remove_family_member',
            '🗑️ Remove Family Member',
            'Remove test family member: Andy Skinner (andrew+1@hispanicalliancesc.com)',
            $nonce
        );
        
        $content .= '</div>';
        
        // Add note about test user
        $content .= '<div class="lgl-testing-note">';
        $content .= '<p><strong>ℹ️ Test Configuration:</strong></p>';
        $content .= '<ul>';
        $content .= '<li>Default Test User: <code>' . $testUserId . '</code></li>';
        $content .= '<li>Membership Variation: <code>68386</code> (Individual - $75)</li>';
        $content .= '<li>Event Variation: <code>83556</code></li>';
        $content .= '<li>Class Product: <code>86825</code></li>';
        $content .= '<li>Family Member Test: <code>Andy Skinner</code> (<code>andrew+1@hispanicalliancesc.com</code>)</li>';
        $content .= '<li>⚠️ Tests run against <strong>LIVE API</strong> - real data will be created/updated in LGL</li>';
        $content .= '</ul>';
        $content .= '</div>';
        
        lgl_render_view('layouts/admin-page', [
            'title' => 'LGL Testing Suite',
            'description' => 'Comprehensive testing for all LGL API operations.',
            'content' => $content
        ]);
    }
    
    /**
     * Render individual test card
     */
    private function renderTestCard(string $testType, string $title, string $description, string $nonce, array $data = []): string {
        $dataAttrs = 'data-test-type="' . esc_attr($testType) . '" ';
        $dataAttrs .= 'data-nonce="' . esc_attr($nonce) . '" ';
        
        foreach ($data as $key => $value) {
            $dataAttrs .= 'data-' . esc_attr($key) . '="' . esc_attr($value) . '" ';
        }
        
        $buttonId = 'lgl-test-' . $testType;
        $resultId = 'lgl-result-' . $testType;
        
        $cardContent = '<div class="lgl-test-card-content">';
        $cardContent .= '<p class="lgl-test-description">' . esc_html($description) . '</p>';
        $cardContent .= '<button type="button" class="button button-primary lgl-test-button" ';
        $cardContent .= 'id="' . esc_attr($buttonId) . '" ' . $dataAttrs . '>';
        $cardContent .= 'Run Test';
        $cardContent .= '</button>';
        $cardContent .= '<div class="lgl-test-result" id="' . esc_attr($resultId) . '" style="margin-top: 15px;"></div>';
        $cardContent .= '</div>';
        
        return lgl_partial('components/card', [
            'title' => $title,
            'content' => $cardContent,
            'class' => 'lgl-test-card'
        ]);
    }
    
    /**
     * Render sync log page
     */
    public function renderSyncLog(): void {
        $this->syncLogPage->render();
    }
    
    /**
     * Render renewal email log page
     */
    public function renderRenewalEmailLog(): void {
        try {
            $container = \UpstateInternational\LGL\Core\ServiceContainer::getInstance();
            
            $page = new RenewalEmailLogPage(
                $this->helper,
                $container->get('admin.operational_data'),
                $container->get('memberships.user_manager')
            );
            $page->render();
        } catch (\Exception $e) {
            $this->helper->error('Failed to render Renewal Email Log page', [
                'error' => $e->getMessage()
            ]);
            wp_die('Error loading Renewal Email Log: ' . esc_html($e->getMessage()));
        }
    }
    
    /**
     * Render debug log page
     */
    public function renderDebugLog(): void {
        if ($this->debugLogPage) {
            $this->debugLogPage->render();
        } else {
            wp_die('Debug log page not available.');
        }
    }
    
    /**
     * Render subscription management page
     */
    public function renderSubscriptionManagement(): void {
        // Check permissions
        if (!current_user_can('manage_options')) {
            wp_die('Sorry, you are not allowed to access this page.');
        }

        // Use the existing shortcode functionality
        $content = \UpstateInternational\LGL\WooCommerce\SubscriptionRenewalManager::adminUpdateAllSubscriptionsShortcode();
        
        lgl_render_view('layouts/admin-page', [
            'title' => 'Subscription Management',
            'description' => 'Comprehensive subscription renewal update tool.',
            'content' => $content
        ]);
    }
    
    // ========================================
    // PRIVATE HELPER METHODS
    // ========================================
    
    /**
     * Lazy-load SettingsManager
     */
    private function getSettingsManager(): ?\UpstateInternational\LGL\Admin\SettingsManager {
        if ($this->settingsManager === null && function_exists('lgl_get_container')) {
            try {
                $container = lgl_get_container();
                if ($container->has('admin.settings_manager')) {
                    $this->settingsManager = $container->get('admin.settings_manager');
                }
            } catch (\Exception $e) {
                // Settings Manager not available
            }
        }
        return $this->settingsManager;
    }
    
    /**
     * Get recent activity data
     */
    private function getRecentActivity(): string {
        if (!function_exists('wc_get_orders')) {
            return '<div class="lgl-activity-list"><p><em>WooCommerce not available</em></p></div>';
        }
        
        // Get recent orders with LGL sync status
        $orders = wc_get_orders([
            'limit' => 10,
            'orderby' => 'date',
            'order' => 'DESC',
            'status' => 'any',
            'meta_query' => [
                [
                    'key' => '_lgl_sync_status',
                    'compare' => 'EXISTS'
                ]
            ]
        ]);
        
        if (empty($orders)) {
            return '<div class="lgl-activity-list"><p><em>No recent sync activity found</em></p></div>';
        }
        
        $activity = '<div class="lgl-activity-list">';
        $activity .= '<ul style="list-style: none; padding: 0; margin: 0;">';
        
        foreach ($orders as $order) {
            $sync_status = $order->get_meta('_lgl_sync_status') ?: 'unknown';
            $order_number = $order->get_order_number();
            $order_date = $order->get_date_created();
            $date_display = $order_date ? $order_date->format('M j, Y g:i a') : 'Unknown';
            $admin_url = $order->get_edit_order_url();
            
            $status_class = 'lgl-status-' . esc_attr($sync_status);
            $status_color = $sync_status === 'synced' ? '#28a745' : ($sync_status === 'partial' ? '#ffc107' : '#dc3545');
            
            $activity .= '<li style="padding: 8px 0; border-bottom: 1px solid #eee;">';
            $activity .= '<strong><a href="' . esc_url($admin_url) . '">#' . esc_html($order_number) . '</a></strong> ';
            $activity .= '<span style="color: #666; font-size: 0.9em;">' . esc_html($date_display) . '</span> ';
            $activity .= '<span class="' . $status_class . '" style="display: inline-block; padding: 2px 8px; border-radius: 3px; font-size: 0.85em; background: ' . $status_color . '20; color: ' . $status_color . '; font-weight: 600;">';
            $activity .= esc_html(ucfirst($sync_status));
            $activity .= '</span>';
            $activity .= '</li>';
        }
        
        $activity .= '</ul>';
        $activity .= '<p style="margin-top: 15px;"><a href="' . admin_url('admin.php?page=lgl-sync-log') . '" class="button button-secondary">View Full Sync Log</a></p>';
        $activity .= '</div>';
        
        return $activity;
    }
    
    /**
     * Handle populate historical statistics request
     */
    public function handlePopulateHistoricalStats(): void {
        // Verify nonce and permissions
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        if (!wp_verify_nonce($_POST['_wpnonce'] ?? '', 'lgl_populate_stats')) {
            wp_die('Security check failed');
        }
        
        try {
            $container = \UpstateInternational\LGL\Core\ServiceContainer::getInstance();
            $operationalData = $container->get('admin.operational_data');
            
            $stats = $operationalData->populateHistoricalStatistics();
            
            // Redirect back with success message
            $redirect_url = add_query_arg([
                'page' => self::MAIN_MENU_SLUG,
                'stats_populated' => '1',
                'constituents' => $stats['total_synced_constituents'] ?? 0,
                'memberships' => $stats['total_memberships'] ?? 0,
                'payments' => $stats['total_payments'] ?? 0
            ], admin_url('admin.php'));
            
            wp_safe_redirect($redirect_url);
            exit;
        } catch (\Exception $e) {
            $this->helper->debug('❌ AdminMenuManager: Failed to populate historical statistics', [
                'error' => $e->getMessage()
            ]);
            
            $redirect_url = add_query_arg([
                'page' => self::MAIN_MENU_SLUG,
                'stats_error' => '1'
            ], admin_url('admin.php'));
            
            wp_safe_redirect($redirect_url);
            exit;
        }
    }
    
    /**
     * Get architecture status
     */
    private function getArchitectureStatus(): string {
        $status = '<div class="lgl-architecture-status">';
        
        // Check modern architecture components
        $checks = [
            'ServiceContainer' => class_exists('\UpstateInternational\LGL\Core\ServiceContainer'),
            'SettingsManager' => class_exists('\UpstateInternational\LGL\Admin\SettingsManager'),
            'ViewRenderer' => class_exists('\UpstateInternational\LGL\Admin\ViewRenderer'),
            'AssetManager' => class_exists('\UpstateInternational\LGL\Admin\AssetManager'),
            'Components' => function_exists('lgl_render_view'),
        ];
        
        foreach ($checks as $component => $exists) {
            $status .= lgl_partial('components/status-item', [
                'label' => $component,
                'value' => $exists ? 'Active' : 'Missing',
                'status' => $exists ? 'success' : 'error'
            ]);
        }
        
        $status .= '</div>';
        return $status;
    }
    
    /**
     * Render API settings form
     */
    private function renderApiSettingsForm(array $settings, string $nonce): string {
        $current_environment = $settings['environment'] ?? 'live';
        
        ob_start();
        ?>
        <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
            <?php wp_nonce_field('lgl_api_settings', '_wpnonce'); ?>
            <input type="hidden" name="action" value="lgl_save_api_settings" />
            
            <table class="form-table">
                <tr>
                    <th><label for="lgl_environment">Environment</label></th>
                    <td>
                        <select name="lgl_environment" id="lgl_environment" class="regular-text">
                            <option value="live" <?php selected($current_environment, 'live'); ?>>Live</option>
                            <option value="dev" <?php selected($current_environment, 'dev'); ?>>Development</option>
                        </select>
                        <p class="description">Select which LGL environment to use for API calls.</p>
                    </td>
                </tr>
            </table>
            
            <h3>Development Environment</h3>
            <table class="form-table">
                <tr>
                    <th><label for="dev_api_url">Dev API URL</label></th>
                    <td>
                        <input type="url" name="dev_api_url" id="dev_api_url" 
                               value="<?php echo esc_attr($settings['dev_api_url'] ?? 'https://api.littlegreenlight.com/api/v1'); ?>" 
                               class="regular-text" placeholder="https://api.littlegreenlight.com/api/v1" />
                        <p class="description">LGL API URL for development environment</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="dev_api_key">Dev API Key</label></th>
                    <td>
                        <input type="password" name="dev_api_key" id="dev_api_key" 
                               value="<?php echo esc_attr($settings['dev_api_key'] ?? ''); ?>" 
                               class="regular-text" />
                        <p class="description">LGL API key for development environment</p>
                    </td>
                </tr>
            </table>
            
            <h3>Live Environment</h3>
            <table class="form-table">
                <tr>
                    <th><label for="live_api_url">Live API URL</label></th>
                    <td>
                        <input type="url" name="live_api_url" id="live_api_url" 
                               value="<?php echo esc_attr($settings['live_api_url'] ?? 'https://api.littlegreenlight.com/api/v1'); ?>" 
                               class="regular-text" placeholder="https://api.littlegreenlight.com/api/v1" />
                        <p class="description">LGL API URL for live/production environment</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="live_api_key">Live API Key</label></th>
                    <td>
                        <input type="password" name="live_api_key" id="live_api_key" 
                               value="<?php echo esc_attr($settings['live_api_key'] ?? ''); ?>" 
                               class="regular-text" />
                        <p class="description">LGL API key for live/production environment</p>
                    </td>
                </tr>
            </table>
            
            <?php submit_button('Save API Settings'); ?>
        </form>
        <?php
        return ob_get_clean();
    }
    
    /**
     * Render LGL sync data form (membership levels, events, funds)
     */
    private function renderSyncDataForm(array $settings, string $nonce): string {
        $levels = $settings['membership_levels'] ?? [];
        $events = $settings['lgl_events'] ?? [];
        $funds = $settings['lgl_funds'] ?? [];
        
        // Get current environment to read/write environment-specific fund IDs
        $settingsManager = $this->getSettingsManager();
        $current_env = $settingsManager ? $settingsManager->getEnvironment() : 'live';
        $env_prefix = $current_env . '_';
        $current_env_label = ucfirst($current_env);
        
        ob_start();
        ?>
        <div class="lgl-sync-data-container">
            <!-- Consolidated Fund IDs Section - MOVED TO TOP -->
            <h2 style="margin-top: 0; border-bottom: 2px solid #2271b1; padding-bottom: 10px;">
                ⚙️ Consolidated Fund IDs (<?php echo esc_html($current_env_label); ?> Environment)
            </h2>
            
            <p class="description" style="margin-top: 15px;">
                Configure the LGL fund IDs used for different order types. These replace individual product-level fund assignments.
                After the LGL fund consolidation, all orders of each type will use these centralized fund IDs. Settings always override product meta fields.
                <strong>Current environment: <?php echo esc_html($current_env_label); ?></strong>
            </p>
            
            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                <?php wp_nonce_field('lgl_fund_settings', '_wpnonce'); ?>
                <input type="hidden" name="action" value="lgl_save_fund_settings" />
                
                <table class="form-table" style="margin-top: 15px;">
                    <tr>
                        <th><label for="fund_id_membership">Membership Fund ID</label></th>
                        <td>
                            <input type="number" id="fund_id_membership" name="fund_id_membership" 
                                   value="<?php 
                                       // Read from environment-specific key, fallback to legacy key, then default
                                       $value = $settings[$env_prefix . 'fund_id_membership'] ?? $settings['fund_id_membership'] ?? ($current_env === 'live' ? 2432 : 2437);
                                       echo esc_attr($value); 
                                   ?>" 
                                   class="regular-text" min="1" />
                            <p class="description">LGL fund ID for membership payments (<?php echo esc_html($current_env_label); ?> environment)</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="fund_id_language_classes">Language Classes Fund ID</label></th>
                        <td>
                            <input type="number" id="fund_id_language_classes" name="fund_id_language_classes" 
                                   value="<?php 
                                       $value = $settings[$env_prefix . 'fund_id_language_classes'] ?? $settings['fund_id_language_classes'] ?? ($current_env === 'live' ? 4132 : 2747);
                                       echo esc_attr($value); 
                                   ?>" 
                                   class="regular-text" min="1" />
                            <p class="description">LGL fund ID for language class registrations (<?php echo esc_html($current_env_label); ?> environment)</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="fund_id_events">Events Fund ID</label></th>
                        <td>
                            <input type="number" id="fund_id_events" name="fund_id_events" 
                                   value="<?php 
                                       $value = $settings[$env_prefix . 'fund_id_events'] ?? $settings['fund_id_events'] ?? ($current_env === 'live' ? 4142 : 4141);
                                       echo esc_attr($value); 
                                   ?>" 
                                   class="regular-text" min="1" />
                            <p class="description">LGL fund ID for event registrations (<?php echo esc_html($current_env_label); ?> environment)</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="fund_id_general">General Fund ID</label></th>
                        <td>
                            <input type="number" id="fund_id_general" name="fund_id_general" 
                                   value="<?php 
                                       $value = $settings[$env_prefix . 'fund_id_general'] ?? $settings['fund_id_general'] ?? ($current_env === 'live' ? 4127 : 4126);
                                       echo esc_attr($value); 
                                   ?>" 
                                   class="regular-text" min="1" />
                            <p class="description">LGL fund ID for general donations (<?php echo esc_html($current_env_label); ?> environment)</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="fund_id_family_member_slots">Family Member Slots Fund ID</label></th>
                        <td>
                            <input type="number" id="fund_id_family_member_slots" name="fund_id_family_member_slots" 
                                   value="<?php 
                                       $value = $settings[$env_prefix . 'fund_id_family_member_slots'] ?? $settings['fund_id_family_member_slots'] ?? 4147;
                                       echo esc_attr($value); 
                                   ?>" 
                                   class="regular-text" min="1" />
                            <p class="description">LGL fund ID for Family Member slot purchases - separate from membership fund (<?php echo esc_html($current_env_label); ?> environment)</p>
                        </td>
                    </tr>
                </table>
                
                <?php submit_button('Save Fund Settings'); ?>
            </form>
            
            <!-- Campaign IDs Section (Auto-Synced) - MOVED RIGHT AFTER FUND IDs -->
            <h2 style="margin-top: 40px; border-bottom: 2px solid #2271b1; padding-bottom: 10px;">
                🎯 Campaign IDs (<?php echo esc_html($current_env_label); ?> Environment)
            </h2>
            
            <p class="description" style="margin-top: 15px;">
                These campaign IDs are automatically synced from the LGL API. They are read-only and updated when you click the sync button below.
                <strong>Current environment: <?php echo esc_html($current_env_label); ?></strong>
            </p>
            
            <table class="form-table" style="margin-top: 15px;">
                <tr>
                    <th><label>Membership Campaign ID</label></th>
                    <td>
                        <input type="text" value="<?php 
                            $value = $settings[$env_prefix . 'campaign_id_membership'] ?? $settings['campaign_id_membership'] ?? 'Not synced';
                            echo esc_attr($value); 
                        ?>" 
                               class="regular-text" readonly style="background: #f0f0f0;" />
                        <p class="description">Auto-synced from LGL campaign "Membership" (<?php echo esc_html($current_env_label); ?> environment)</p>
                    </td>
                </tr>
                <tr>
                    <th><label>Language Programs Campaign ID</label></th>
                    <td>
                        <input type="text" value="<?php 
                            $value = $settings[$env_prefix . 'campaign_id_language_classes'] ?? $settings['campaign_id_language_classes'] ?? 'Not synced';
                            echo esc_attr($value); 
                        ?>" 
                               class="regular-text" readonly style="background: #f0f0f0;" />
                        <p class="description">Auto-synced from LGL campaign "Language Programs" (<?php echo esc_html($current_env_label); ?> environment)</p>
                    </td>
                </tr>
                <tr>
                    <th><label>Events Campaign ID</label></th>
                    <td>
                        <input type="text" value="<?php 
                            $value = $settings[$env_prefix . 'campaign_id_events'] ?? $settings['campaign_id_events'] ?? 'Not synced';
                            echo esc_attr($value); 
                        ?>" 
                               class="regular-text" readonly style="background: #f0f0f0;" />
                        <p class="description">Auto-synced from LGL campaign "Events" (<?php echo esc_html($current_env_label); ?> environment)</p>
                    </td>
                </tr>
            </table>
            
            <p style="margin-top: 20px;">
                <a href="<?php echo admin_url('admin-post.php?action=lgl_sync_ids&_wpnonce=' . wp_create_nonce('lgl_sync_ids')); ?>" 
                   class="button button-secondary">
                    🔄 Sync Fund & Campaign IDs from LGL API
                </a>
                <span class="description" style="margin-left: 10px;">Syncs Fund and Campaign IDs for the <strong><?php echo esc_html($current_env_label); ?></strong> environment</span>
                <span id="lgl-sync-ids-status" style="margin-left: 15px; display: inline-block; min-width: 200px;"></span>
            </p>
            
            <!-- Cart Validation Rules Section - MOVED AFTER CAMPAIGN IDs -->
            <h2 style="margin-top: 40px; border-bottom: 2px solid #2271b1; padding-bottom: 10px;">
                🛒 Cart Validation Rules
            </h2>
            
            <p class="description" style="margin-top: 15px;">
                Configure validation rules for the shopping cart, particularly for family member slot purchases.
            </p>
            
            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                <?php wp_nonce_field('lgl_fund_settings', '_wpnonce'); ?>
                <input type="hidden" name="action" value="lgl_save_fund_settings" />
                
                <table class="form-table" style="margin-top: 15px;">
                    <tr>
                        <th><label>Cart Validation Settings</label></th>
                        <td>
                            <fieldset>
                                <label>
                                    <input type="checkbox" name="cart_validation[require_membership_for_family_members]" value="1" 
                                           <?php 
                                           $cart_validation = $settings['cart_validation'] ?? [];
                                           checked($cart_validation['require_membership_for_family_members'] ?? true, true); 
                                           ?> />
                                    Require membership when purchasing family member slots
                                </label>
                                <p class="description">If checked, guests must add a membership to cart when purchasing family member slots</p>
                            </fieldset>
                            
                            <fieldset style="margin-top: 15px;">
                                <label>
                                    Maximum Family Members:
                                    <input type="number" name="cart_validation[max_family_members]" 
                                           value="<?php 
                                           $cart_validation = $settings['cart_validation'] ?? [];
                                           echo esc_attr($cart_validation['max_family_members'] ?? 6); 
                                           ?>" 
                                           min="1" max="20" style="width: 80px; margin-left: 10px;" />
                                </label>
                                <p class="description">Maximum number of family members allowed per membership (default: 6)</p>
                            </fieldset>
                            
                            <fieldset style="margin-top: 15px;">
                                <label>
                                    <input type="checkbox" name="cart_validation[allow_guest_family_member_purchase]" value="1" 
                                           <?php 
                                           $cart_validation = $settings['cart_validation'] ?? [];
                                           checked($cart_validation['allow_guest_family_member_purchase'] ?? false, true); 
                                           ?> />
                                    Allow guests to purchase family member slots without membership
                                </label>
                                <p class="description">If checked, guests can purchase family member slots without adding a membership to cart (not recommended)</p>
                            </fieldset>
                        </td>
                    </tr>
                </table>
                
                <?php submit_button('Save Cart Validation Settings'); ?>
            </form>
            
                    <!-- Role & Group Mappings Section -->
                    <h3 style="margin-top: 30px; border-bottom: 1px solid #ccc; padding-bottom: 8px;">
                        👥 Role & Group Mappings
                    </h3>
                    
                    <p class="description" style="margin-top: 15px;">
                        Configure how WordPress roles map to LGL Groups. When coupon codes are applied during checkout, 
                        users are automatically assigned WordPress roles and synced to corresponding LGL Groups.
                    </p>
                    
                    <?php
                    $role_group_mappings = $settings['role_group_mappings'] ?? [];
                    $coupon_role_mappings = $settings['coupon_role_mappings'] ?? [];
                    ?>
                    
                    <form method="post" action="<?php echo admin_url('admin-post.php'); ?>" id="lgl-role-mappings-form">
                        <?php wp_nonce_field('lgl_role_mappings_settings', '_wpnonce'); ?>
                        <input type="hidden" name="action" value="lgl_save_role_mappings" />
                        
                        <h4 style="margin-top: 20px;">Role to LGL Group Mappings</h4>
                        <p class="description">
                            Map WordPress roles to LGL Groups. Users with these roles will be automatically added to the corresponding LGL Group.
                            <strong>Group IDs are automatically synced from your LGL instance.</strong> Click the "Sync Groups" button below to fetch the latest group IDs.
                        </p>
                        
                        <p style="margin-top: 15px; margin-bottom: 20px;">
                            <a href="<?php echo admin_url('admin-post.php?action=lgl_sync_groups&_wpnonce=' . wp_create_nonce('lgl_sync_groups')); ?>" 
                               class="button button-secondary">
                                🔄 Sync Groups from LGL API
                            </a>
                            <span class="description" style="margin-left: 10px;">Fetches group IDs from your connected LGL instance (<strong><?php echo esc_html($current_env_label); ?></strong> environment)</span>
                        </p>
                        
                        <table class="form-table" style="margin-top: 15px;">
                            <tr>
                                <th><label>Teacher Role</label></th>
                                <td>
                                    <input type="number" name="role_group_mappings[ui_teacher][lgl_group_id]" 
                                           value="<?php echo esc_attr($role_group_mappings['ui_teacher']['lgl_group_id'] ?? ''); ?>" 
                                           class="regular-text" min="1" placeholder="Auto-synced from LGL" />
                                    <p class="description">LGL Group ID for Teacher role (auto-synced from LGL group "Teacher")</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label>Board Member Role</label></th>
                                <td>
                                    <input type="number" name="role_group_mappings[ui_board][lgl_group_id]" 
                                           value="<?php echo esc_attr($role_group_mappings['ui_board']['lgl_group_id'] ?? ''); ?>" 
                                           class="regular-text" min="1" placeholder="Auto-synced from LGL" />
                                    <p class="description">LGL Group ID for Board Member role (auto-synced from LGL group "Board Member")</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label>VIP Role</label></th>
                                <td>
                                    <input type="number" name="role_group_mappings[ui_vip][lgl_group_id]" 
                                           value="<?php echo esc_attr($role_group_mappings['ui_vip']['lgl_group_id'] ?? ''); ?>" 
                                           class="regular-text" min="1" placeholder="Auto-synced from LGL" />
                                    <p class="description">LGL Group ID for VIP role (auto-synced from LGL group "Staff" or "VIP")</p>
                                </td>
                            </tr>
                        </table>
                        
                        <h4 style="margin-top: 30px;">Scholarship Group IDs</h4>
                        <p class="description">
                            Group IDs for scholarship recipients. These are automatically synced from your LGL instance when groups are named "Partial Scholarship Recipients" / "Scholarship - Partial" or "Full Scholarship Recipients" / "Scholarship - Full".
                        </p>
                        
                        <table class="form-table" style="margin-top: 15px;">
                            <tr>
                                <th><label>Partial Scholarship Group ID</label></th>
                                <td>
                                    <input type="text" value="<?php echo esc_attr($settings['group_id_scholarship_partial'] ?? 'Not synced'); ?>" 
                                           class="regular-text" readonly style="background: #f0f0f0;" />
                                    <p class="description">Auto-synced from LGL group "Partial Scholarship Recipients" or "Scholarship - Partial"</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label>Full Scholarship Group ID</label></th>
                                <td>
                                    <input type="text" value="<?php echo esc_attr($settings['group_id_scholarship_full'] ?? 'Not synced'); ?>" 
                                           class="regular-text" readonly style="background: #f0f0f0;" />
                                    <p class="description">Auto-synced from LGL group "Full Scholarship Recipients" or "Scholarship - Full"</p>
                                </td>
                            </tr>
                        </table>
                        
                        <h4 style="margin-top: 30px;">Coupon Code to Role Mappings <span style="color: #d63638; font-size: 0.9em;">(Legacy Fallback)</span></h4>
                        <div class="notice notice-info inline" style="margin: 15px 0; padding: 10px;">
                            <p><strong>⚠️ Preferred Method:</strong> Configure role assignments directly on each WooCommerce coupon using the "Assign WordPress Role" field in the coupon edit screen. This provides more flexibility and allows you to set scholarship types per coupon.</p>
                            <p><strong>Legacy Method:</strong> The settings below are kept for backward compatibility. They will only be used if a coupon doesn't have role assignment configured in its meta fields.</p>
                            <p><strong>How to use the preferred method:</strong> Go to <a href="<?php echo admin_url('edit.php?post_type=shop_coupon'); ?>">WooCommerce → Coupons</a>, edit any coupon, and use the "Assign WordPress Role" dropdown field.</p>
                        </div>
                        <p class="description">Map coupon codes (uppercase) to WordPress roles. <strong>This is a fallback method</strong> - role assignments configured directly on coupons take precedence.</p>
                        
                        <table class="form-table" style="margin-top: 15px;">
                            <tr>
                                <th><label>Teacher Coupon</label></th>
                                <td>
                                    <input type="text" name="coupon_role_mappings[TEACHER2024]" 
                                           value="<?php echo esc_attr($coupon_role_mappings['TEACHER2024'] ?? 'ui_teacher'); ?>" 
                                           class="regular-text" placeholder="ui_teacher" />
                                    <p class="description">Role assigned when coupon code "TEACHER2024" is used</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label>Board Member Coupon</label></th>
                                <td>
                                    <input type="text" name="coupon_role_mappings[BOARD2024]" 
                                           value="<?php echo esc_attr($coupon_role_mappings['BOARD2024'] ?? 'ui_board'); ?>" 
                                           class="regular-text" placeholder="ui_board" />
                                    <p class="description">Role assigned when coupon code "BOARD2024" is used</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label>VIP Coupon</label></th>
                                <td>
                                    <input type="text" name="coupon_role_mappings[VIP2024]" 
                                           value="<?php echo esc_attr($coupon_role_mappings['VIP2024'] ?? 'ui_vip'); ?>" 
                                           class="regular-text" placeholder="ui_vip" />
                                    <p class="description">Role assigned when coupon code "VIP2024" is used</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label>Partial Scholarship Coupon</label></th>
                                <td>
                                    <input type="text" name="coupon_role_mappings[SCHOLARSHIP25]" 
                                           value="<?php echo esc_attr($coupon_role_mappings['SCHOLARSHIP25'] ?? 'ui_member'); ?>" 
                                           class="regular-text" placeholder="ui_member" />
                                    <p class="description">Role assigned when coupon code "SCHOLARSHIP25" is used (100-200% poverty level)</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label>Full Scholarship Coupon</label></th>
                                <td>
                                    <input type="text" name="coupon_role_mappings[SCHOLARSHIP100]" 
                                           value="<?php echo esc_attr($coupon_role_mappings['SCHOLARSHIP100'] ?? 'ui_member'); ?>" 
                                           class="regular-text" placeholder="ui_member" />
                                    <p class="description">Role assigned when coupon code "SCHOLARSHIP100" is used (Below 100% poverty level)</p>
                                </td>
                            </tr>
                        </table>
                        
                        <?php submit_button('Save Role Mappings', 'primary', 'submit', false, ['id' => 'save-role-mappings']); ?>
                    </form>
                    
                    <!-- Reference Data Section - MOVED TO BOTTOM -->
            <div style="margin-top: 60px; padding-top: 30px; border-top: 2px solid #ddd;">
                <h2 style="border-bottom: 1px solid #ccc; padding-bottom: 10px;">
                    📚 Reference Data (Read-Only)
                </h2>
                
                <p class="description" style="margin-top: 15px;">
                    <strong>Note:</strong> These imports are for reference only. They do not affect order processing, which uses product meta fields (<code>_ui_lgl_sync_id</code>) and the consolidated fund settings above. 
                    Click the import buttons below to fetch the latest data from the LGL API (all pages will be retrieved).
                </p>
                
                <!-- Membership Levels Section - Scrollable -->
                <div style="margin-top: 30px; border: 1px solid #ddd; border-radius: 4px; padding: 15px; background: #f9f9f9;">
                    <h3 style="margin-top: 0; border-bottom: 1px solid #ccc; padding-bottom: 8px;">
                        📋 Membership Levels
                    </h3>
                    
                    <div style="max-height: 300px; overflow-y: auto; border: 1px solid #ddd; background: #fff; padding: 10px;">
                        <table class="widefat" style="margin: 0;">
                            <thead style="position: sticky; top: 0; background: #fff; z-index: 10;">
                                <tr>
                                    <th>Level Name</th>
                                    <th>LGL Level ID</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($levels)): ?>
                                    <tr><td colspan="2"><em>No membership levels imported yet. Use the button below to import.</em></td></tr>
                                <?php else: ?>
                                    <?php foreach ($levels as $level): ?>
                                        <tr>
                                            <td><?php echo esc_html($level['level_name'] ?? ''); ?></td>
                                            <td><?php echo esc_html($level['lgl_membership_level_id'] ?? ''); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <p style="margin-top: 15px; margin-bottom: 0;">
                        <button type="button" id="lgl-import-levels" class="button button-secondary" style="padding: 8px 20px; height: auto;">
                            🔄 Import Membership Levels
                        </button>
                        <span id="lgl-import-levels-status" style="margin-left: 15px; display: inline-block; min-width: 200px;"></span>
                    </p>
                </div>
                
                <!-- Events Section - Scrollable -->
                <div style="margin-top: 30px; border: 1px solid #ddd; border-radius: 4px; padding: 15px; background: #f9f9f9;">
                    <h3 style="margin-top: 0; border-bottom: 1px solid #ccc; padding-bottom: 8px;">
                        🎉 Events
                    </h3>
                    
                    <div style="max-height: 300px; overflow-y: auto; border: 1px solid #ddd; background: #fff; padding: 10px;">
                        <table class="widefat" style="margin: 0;">
                            <thead style="position: sticky; top: 0; background: #fff; z-index: 10;">
                                <tr>
                                    <th>Event Name</th>
                                    <th>LGL Event ID</th>
                                    <th>Date</th>
                                    <th>Description</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($events)): ?>
                                    <tr><td colspan="4"><em>No events imported yet. Use the button below to import.</em></td></tr>
                                <?php else: ?>
                                    <?php foreach ($events as $event): ?>
                                        <tr>
                                            <td><?php echo esc_html($event['name'] ?? ''); ?></td>
                                            <td><?php echo esc_html($event['lgl_event_id'] ?? ''); ?></td>
                                            <td><?php echo esc_html($event['date'] ?? ''); ?></td>
                                            <td><?php echo esc_html(wp_trim_words($event['description'] ?? '', 10)); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <p style="margin-top: 15px; margin-bottom: 0;">
                        <button type="button" id="lgl-import-events" class="button button-secondary" style="padding: 8px 20px; height: auto;">
                            🔄 Import Events
                        </button>
                        <span id="lgl-import-events-status" style="margin-left: 15px; display: inline-block; min-width: 200px;"></span>
                    </p>
                </div>
                
                <!-- Funds Section - Scrollable -->
                <div style="margin-top: 30px; border: 1px solid #ddd; border-radius: 4px; padding: 15px; background: #f9f9f9;">
                    <h3 style="margin-top: 0; border-bottom: 1px solid #ccc; padding-bottom: 8px;">
                        💰 Funds
                    </h3>
                    
                    <div style="max-height: 300px; overflow-y: auto; border: 1px solid #ddd; background: #fff; padding: 10px;">
                        <table class="widefat" style="margin: 0;">
                            <thead style="position: sticky; top: 0; background: #fff; z-index: 10;">
                                <tr>
                                    <th>Fund Name</th>
                                    <th>LGL Fund ID</th>
                                    <th>Code</th>
                                    <th>Description</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($funds)): ?>
                                    <tr><td colspan="4"><em>No funds imported yet. Use the button below to import.</em></td></tr>
                                <?php else: ?>
                                    <?php foreach ($funds as $fund): ?>
                                        <tr>
                                            <td><?php echo esc_html($fund['name'] ?? ''); ?></td>
                                            <td><?php echo esc_html($fund['lgl_fund_id'] ?? ''); ?></td>
                                            <td><?php echo esc_html($fund['code'] ?? ''); ?></td>
                                            <td><?php echo esc_html(wp_trim_words($fund['description'] ?? '', 10)); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <p style="margin-top: 15px; margin-bottom: 0;">
                        <button type="button" id="lgl-import-funds" class="button button-secondary" style="padding: 8px 20px; height: auto;">
                            🔄 Import Funds
                        </button>
                        <span id="lgl-import-funds-status" style="margin-left: 15px; display: inline-block; min-width: 200px;"></span>
                    </p>
                </div>
            </div>
        </div>
        
        <script type="text/javascript">
        jQuery(document).ready(function($) {
            // Generic AJAX import handler
            function handleImport(type, action, nonceValue, btnId, statusId) {
                var $btn = $(btnId);
                var $status = $(statusId);
                
                // Disable button and show loading state
                $btn.prop('disabled', true).text('⏳ Importing...');
                $status.html('<span class="spinner is-active" style="float: none; margin: 0;"></span> <em>Fetching ' + type + ' from LGL...</em>');
                
                $.ajax({
                    url: ajaxurl,
                    method: 'POST',
                    data: {
                        action: action,
                        nonce: nonceValue
                    },
                    success: function(response) {
                        if (response.success) {
                            $status.html('<span style="color: #46b450; font-weight: 600;">✓ Success!</span> ' + 
                                        '<span style="color: #666;">' + response.data.message + '</span>');
                            
                            // Reload page after 1.5 seconds to show imported data
                            setTimeout(function() {
                                location.reload();
                            }, 1500);
                        } else {
                            var errorMsg = response.data && response.data.message ? response.data.message : 'Import failed';
                            $status.html('<span style="color: #dc3232; font-weight: 600;">✗ Error:</span> ' + 
                                        '<span style="color: #666;">' + errorMsg + '</span>');
                            $btn.prop('disabled', false).text('🔄 Import ' + type);
                        }
                    },
                    error: function(jqXHR, textStatus, errorThrown) {
                        console.error('AJAX Error:', textStatus, errorThrown);
                        $status.html('<span style="color: #dc3232; font-weight: 600;">✗ Error:</span> ' + 
                                    '<span style="color: #666;">Failed to connect to server. Please check your connection and try again.</span>');
                        $btn.prop('disabled', false).text('🔄 Import ' + type);
                    }
                });
            }
            
            // Membership Levels Import
            $('#lgl-import-levels').on('click', function() {
                handleImport(
                    'Membership Levels',
                    'lgl_import_membership_levels',
                    '<?php echo wp_create_nonce("lgl_import_levels"); ?>',
                    '#lgl-import-levels',
                    '#lgl-import-levels-status'
                );
            });
            
            // Events Import
            $('#lgl-import-events').on('click', function() {
                handleImport(
                    'Events',
                    'lgl_import_events',
                    '<?php echo wp_create_nonce("lgl_import_events"); ?>',
                    '#lgl-import-events',
                    '#lgl-import-events-status'
                );
            });
            
            // Funds Import
            $('#lgl-import-funds').on('click', function() {
                handleImport(
                    'Funds',
                    'lgl_import_funds',
                    '<?php echo wp_create_nonce("lgl_import_funds"); ?>',
                    '#lgl-import-funds',
                    '#lgl-import-funds-status'
                );
            });
        });
        </script>
        
        <?php
        return ob_get_clean();
    }
    
    /**
     * Render advanced settings form
     */
    private function renderAdvancedSettingsForm(array $settings, string $nonce): string {
        ob_start();
        ?>
        <!-- Email Blocking Notice -->
        <div class="notice notice-info" style="margin: 20px 0; border-left-color: #2271b1;">
            <h3 style="margin-top: 0;">📧 Email Blocking Configuration</h3>
            <p><strong>⚠️ Note:</strong> The LGL Email Blocker module has been disabled due to conflicts with WPSMTP Pro.</p>
            <p>Email blocking is now handled by <strong>WPSMTP Pro</strong> plugin's email blocking module.</p>
            <p><strong>To configure email blocking:</strong></p>
            <ul style="list-style: disc; margin-left: 20px;">
                <li>Go to: <strong>WordPress Admin → WP Mail SMTP → Settings → Email Controls</strong></li>
                <li>Use WPSMTP Pro's built-in email blocking features</li>
            </ul>
        </div>
        
        <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
            <?php wp_nonce_field('lgl_debug_settings', '_wpnonce'); ?>
            <input type="hidden" name="action" value="lgl_save_debug_settings" />
            
            <table class="form-table">
                <tr>
                    <th>Debug Mode</th>
                    <td>
                        <label>
                            <input type="checkbox" name="lgl_debug_mode" value="1" 
                                   <?php checked(!empty($settings['debug_mode'])); ?> />
                            Enable debug logging
                        </label>
                        <p class="description">When enabled, logs are written to <code>src/logs/lgl-api.log</code></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="lgl_log_level">Log Level</label></th>
                    <td>
                        <select name="lgl_log_level" id="lgl_log_level" class="regular-text">
                            <option value="error" <?php selected($settings['log_level'] ?? 'debug', 'error'); ?>>Error Only</option>
                            <option value="warning" <?php selected($settings['log_level'] ?? 'debug', 'warning'); ?>>Warning & Error</option>
                            <option value="info" <?php selected($settings['log_level'] ?? 'debug', 'info'); ?>>Info, Warning & Error</option>
                            <option value="debug" <?php selected($settings['log_level'] ?? 'debug', 'debug'); ?>>Debug (All Messages)</option>
                        </select>
                        <p class="description">
                            <strong>Error:</strong> Only critical errors<br>
                            <strong>Warning:</strong> Errors + warnings<br>
                            <strong>Info:</strong> Errors + warnings + informational messages<br>
                            <strong>Debug:</strong> All messages (most verbose)
                        </p>
                    </td>
                </tr>
                <tr>
                    <th>Test Mode</th>
                    <td>
                        <label>
                            <input type="checkbox" name="lgl_test_mode" value="1" 
                                   <?php checked(!empty($settings['test_mode'])); ?> />
                            Enable test mode (no live API calls)
                        </label>
                    </td>
                </tr>
            </table>
            
            <?php submit_button('Save Advanced Settings'); ?>
        </form>
        <?php
        return ob_get_clean();
    }
}
