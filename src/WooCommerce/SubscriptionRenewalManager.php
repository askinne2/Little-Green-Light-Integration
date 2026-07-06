<?php
/**
 * WooCommerce Subscription Renewal Manager
 * 
 * Comprehensive solution to set all subscriptions to manual renewal
 * and prevent auto-renewals across all subscription statuses.
 * Compatible with WooCommerce HPOS (High-Performance Order Storage).
 * 
 * @package UpstateInternational\LGL
 * @since 2.0.0
 */

namespace UpstateInternational\LGL\WooCommerce;

use UpstateInternational\LGL\LGL\Helper;

/**
 * Subscription Renewal Manager Class
 * 
 * Manages subscription renewal settings with proper error handling and logging
 */
class SubscriptionRenewalManager {
    
    /**
     * Option key for tracking renewal updates
     */
    const UPDATE_OPTION_KEY = 'lgl_subscription_renewal_update_done';
    
    /**
     * Initialize subscription renewal management
     */
    public static function init(): void {
        
        // Register shortcodes
        add_shortcode('lgl_run_subscription_renewal', [static::class, 'renewalShortcode']);
        add_shortcode('lgl_display_manual_renewal_status', [static::class, 'displayManualRenewalShortcode']);
        add_shortcode('admin_subscription_stats', [static::class, 'adminSubscriptionStatsShortcode']);
        add_shortcode('admin_update_all_subscriptions', [static::class, 'adminUpdateAllSubscriptionsShortcode']);
        
        // Legacy shortcode support (will be deprecated)
        add_shortcode('run_subscription_renewal', [static::class, 'legacyRenewalShortcode']);
        add_shortcode('display_requires_manual_renewal', [static::class, 'legacyDisplayShortcode']);
        
        // Register AJAX handler for batched processing
        add_action('wp_ajax_lgl_process_subscription_batch', [static::class, 'handleBatchAjax']);
        
        // Register prevention hooks
        static::registerPreventionHooks();
        
        // Enqueue frontend styles
        add_action('wp_enqueue_scripts', [static::class, 'enqueueStyles']);
        
    }
    
    /**
     * Enqueue frontend styles for subscription status display
     */
    public static function enqueueStyles(): void {
        wp_enqueue_style(
            'lgl-subscription-status',
            plugin_dir_url(dirname(__DIR__)) . 'assets/css/subscription-status.css',
            [],
            '2.0.0'
        );
    }
    
    /**
     * Register prevention hooks to automatically enforce manual renewal
     */
    private static function registerPreventionHooks(): void {
        // Force manual renewal on new subscriptions
        add_action('woocommerce_new_subscription', [static::class, 'forceManualRenewalOnNew'], 10, 1);
        add_action('woocommerce_subscription_created', [static::class, 'forceManualRenewalOnNew'], 10, 1);
        
        // Force manual renewal on status changes
        add_action('woocommerce_subscription_status_updated', [static::class, 'forceManualRenewalOnStatusChange'], 10, 3);
        
        // Force manual renewal on payment method updates
        add_action('woocommerce_subscription_payment_method_updated', [static::class, 'forceManualRenewalOnNew'], 10, 1);
        
        // Prevent renewal orders for legacy products
        add_action('woocommerce_scheduled_subscription_payment', [static::class, 'preventLegacyProductRenewal'], 5, 1);
    }
    
    /**
     * Force manual renewal on a subscription object
     * 
     * @param mixed $subscription Subscription object or ID
     */
    public static function forceManualRenewalOnNew($subscription): void {
        // Handle case where hook passes subscription ID instead of object
        if (is_int($subscription) || (is_numeric($subscription) && !is_object($subscription))) {
            $subscription_id = (int) $subscription;
            $subscription = wcs_get_subscription($subscription_id);
            
            // If subscription doesn't exist yet, it will be handled by another hook
            if (!$subscription) {
                Helper::getInstance()->debug("Warning: Subscription #{$subscription_id} not found in forceManualRenewalOnNew - will be handled by another hook");
                return;
            }
        }
        
        // Verify we have a subscription object
        if (!$subscription || !is_a($subscription, 'WC_Subscription')) {
            Helper::getInstance()->debug("Warning: forceManualRenewalOnNew received invalid subscription: " . gettype($subscription));
            return;
        }
        
        try {
            if ($subscription->get_requires_manual_renewal() !== true) {
                $subscription->set_requires_manual_renewal(true);
                $subscription->save();
                Helper::getInstance()->debug("Auto-enforced manual renewal on subscription #{$subscription->get_id()}");
            }
        } catch (\Exception $e) {
            Helper::getInstance()->debug("Error enforcing manual renewal on subscription #{$subscription->get_id()}: " . $e->getMessage());
        }
    }
    
    /**
     * Force manual renewal on subscription status change
     * 
     * @param mixed $subscription Subscription object or ID
     * @param string $new_status New subscription status
     * @param string $old_status Old subscription status
     */
    public static function forceManualRenewalOnStatusChange($subscription, string $new_status, string $old_status): void {
        // Handle case where subscription might be an ID
        if (is_int($subscription) || (is_numeric($subscription) && !is_object($subscription))) {
            $subscription = wcs_get_subscription((int) $subscription);
        }
        
        if ($subscription && is_a($subscription, 'WC_Subscription')) {
            try {
                if ($subscription->get_requires_manual_renewal() !== true) {
                    $subscription->set_requires_manual_renewal(true);
                    $subscription->save();
                    Helper::getInstance()->debug("Enforced manual renewal on subscription #{$subscription->get_id()} during status change from {$old_status} to {$new_status}");
                }
            } catch (\Exception $e) {
                Helper::getInstance()->debug("Error enforcing manual renewal on subscription status change: " . $e->getMessage());
            }
        }
    }
    
    /**
     * Check if subscription contains legacy products
     * 
     * @param \WC_Subscription $subscription Subscription object
     * @return bool True if subscription contains legacy products
     */
    private static function hasLegacyProducts(\WC_Subscription $subscription): bool {
        // NEW membership product names (2025+) - these are NOT legacy
        $new_membership_names = [
            'Gateway Member',
            'Crossroads Collective',
            'World Horizon Patron',
            'Family Member' // Token-based family slot product
        ];
        
        $legacy_product_names = [
            'Membership - Individual',
            'Membership - Family',
            'Membership - Legacy',
            'Daily Membership',
            'Member', // Legacy name (new name is "Gateway Member")
            'Supporter', // Legacy name (new name is "Crossroads Collective")
            'Patron' // Legacy name (new name is "World Horizon Patron")
        ];
        
        $items = $subscription->get_items();
        
        // PERFORMANCE FIX: Early exit if no items
        if (empty($items)) {
            return false;
        }
        
        $has_legacy_item = false;
        $has_new_item = false;
        
        foreach ($items as $item) {
            $product_name = $item->get_name();
            
            Helper::getInstance()->debug('🔍 Checking subscription item for legacy detection', [
                'subscription_id' => $subscription->get_id(),
                'product_name' => $product_name
            ]);
            
            // FIRST: Check if it's a NEW membership product (explicit exclusion)
            // This prevents false positives where "Member" might match "Gateway Member"
            $matched_new_product = false;
            foreach ($new_membership_names as $new_name) {
                if (stripos($product_name, $new_name) !== false) {
                    // This is a NEW membership product, NOT legacy
                    Helper::getInstance()->debug('✅ New membership product detected in item', [
                        'subscription_id' => $subscription->get_id(),
                        'product_name' => $product_name,
                        'new_membership_match' => $new_name
                    ]);
                    $matched_new_product = true;
                    $has_new_item = true;
                    break;
                }
            }
            
            // If it matched a new product, skip legacy check for this item
            if ($matched_new_product) {
                continue; // Check next item
            }
            
            // SECOND: Check if product name matches any legacy pattern
            foreach ($legacy_product_names as $legacy_name) {
                if (stripos($product_name, $legacy_name) !== false) {
                    Helper::getInstance()->debug('✅ Legacy product detected in subscription', [
                        'subscription_id' => $subscription->get_id(),
                        'product_name' => $product_name,
                        'legacy_match' => $legacy_name
                    ]);
                    $has_legacy_item = true;
                    break; // Found legacy item, but continue checking other items
                }
            }
        }
        
        // If subscription has ANY legacy items, it's a legacy subscription
        // (Even if it also has new items, if it has legacy items, show the upgrade notice)
        if ($has_legacy_item) {
            Helper::getInstance()->debug('✅ Subscription contains legacy products', [
                'subscription_id' => $subscription->get_id(),
                'has_legacy_item' => $has_legacy_item,
                'has_new_item' => $has_new_item
            ]);
            return true;
        }
        
        // If we get here, no legacy products were found
        Helper::getInstance()->debug('ℹ️ No legacy products found in subscription', [
            'subscription_id' => $subscription->get_id(),
            'items_checked' => count($items),
            'has_new_item' => $has_new_item
        ]);
        
        return false;
    }
    
    /**
     * Prevent renewal orders for legacy products
     * Cancels subscription instead of creating renewal order
     * 
     * @param int $subscription_id Subscription ID
     * @return void
     */
    public static function preventLegacyProductRenewal(int $subscription_id): void {
        $subscription = wcs_get_subscription($subscription_id);
        
        if (!$subscription || !is_a($subscription, 'WC_Subscription')) {
            return;
        }
        
        // Only process active subscriptions
        if (!$subscription->has_status(['active', 'on-hold'])) {
            return;
        }
        
        // Check if subscription contains legacy products
        if (!static::hasLegacyProducts($subscription)) {
            return; // Not a legacy product, allow normal renewal
        }
        
        // Suppress email for this single cancellation
        add_filter('woocommerce_email_enabled_cancelled_subscription', '__return_false', 999);
        add_filter('woocommerce_email_enabled_customer_cancelled_subscription', '__return_false', 999);
        
        try {
            // Cancel the subscription to prevent renewal order
            $subscription->update_status('pending-cancel', 'Legacy product - subscription cancelled to prevent renewal at old pricing');
            
            Helper::getInstance()->info('Prevented legacy product renewal - subscription cancelled', [
                'subscription_id' => $subscription_id,
                'status' => 'pending-cancel',
                'reason' => 'Legacy product renewal prevented'
            ]);
            
        } catch (\Exception $e) {
            Helper::getInstance()->error('Error preventing legacy product renewal', [
                'subscription_id' => $subscription_id,
                'error' => $e->getMessage()
            ]);
        } finally {
            // Remove email suppression
            remove_filter('woocommerce_email_enabled_cancelled_subscription', '__return_false', 999);
            remove_filter('woocommerce_email_enabled_customer_cancelled_subscription', '__return_false', 999);
        }
    }
    
    /**
     * Batch size for processing subscriptions
     */
    const BATCH_SIZE = 50;
    
    /**
     * Transient key for storing batch progress
     */
    const BATCH_PROGRESS_KEY = 'lgl_subscription_renewal_batch_progress';
    
    /**
     * Run comprehensive subscription renewal update (batched version)
     * Updates ALL subscriptions regardless of status to require manual renewal
     * Also cancels subscriptions with legacy products (sets to pending-cancel)
     * 
     * Processes subscriptions in batches to prevent gateway timeouts
     * 
     * @param int|null $batch_number Batch number to process (null = start new batch)
     * @return array Report of updates
     */
    public static function runComprehensiveSubscriptionRenewalUpdate(?int $batch_number = null): array {
        Helper::getInstance()->debug('=== COMPREHENSIVE SUBSCRIPTION RENEWAL UPDATE STARTED ===');
        Helper::getInstance()->debug('Time: ' . current_time('mysql'));
        Helper::getInstance()->debug('Batch number: ' . ($batch_number ?? 'new'));

        // Suppress WooCommerce emails during bulk processing
        add_filter('woocommerce_email_enabled_cancelled_subscription', '__return_false', 999);
        add_filter('woocommerce_email_enabled_customer_cancelled_subscription', '__return_false', 999);
        add_filter('woocommerce_email_enabled_customer_on_hold_subscription', '__return_false', 999);

        try {
            // Get batch progress if resuming
            $progress = null;
            if ($batch_number !== null) {
                $progress = get_transient(self::BATCH_PROGRESS_KEY);
                if (!$progress) {
                    Helper::getInstance()->error('Batch progress not found - cannot resume');
                    return [
                        'error' => 'Batch progress not found. Please start a new update.',
                        'total' => 0,
                        'updated' => 0,
                        'already_manual' => 0,
                        'cancelled_legacy' => 0,
                        'failed' => 0,
                        'batch_complete' => false
                    ];
                }
            }
            
            // Get ALL subscription IDs (lightweight query - just IDs)
            $all_statuses = ['active', 'on-hold', 'pending', 'pending-cancel', 'cancelled', 'expired'];
            
            if ($progress === null) {
                // Starting new batch - get all subscription IDs using lightweight query
                global $wpdb;
                $status_placeholders = array_map(function($status) { return 'wc-' . $status; }, $all_statuses);
                $placeholders = implode(',', array_fill(0, count($status_placeholders), '%s'));
                $query = $wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} 
                     WHERE post_type = 'shop_subscription' 
                     AND post_status IN ($placeholders)
                     ORDER BY ID ASC",
                    ...$status_placeholders
                );
                $subscription_ids = $wpdb->get_col($query);
                
                $total_subscriptions = count($subscription_ids);
                Helper::getInstance()->debug('Total subscriptions found: ' . $total_subscriptions);
                
                // Initialize progress
                $progress = [
                    'total' => $total_subscriptions,
                    'processed' => 0,
                    'batch_number' => 0,
                    'subscription_ids' => $subscription_ids,
                    'report' => [
                        'total' => 0,
                        'updated' => 0,
                        'already_manual' => 0,
                        'cancelled_legacy' => 0,
                        'failed' => 0,
                        'by_status' => [],
                        'updated_ids' => [],
                        'cancelled_ids' => [],
                        'failed_ids' => []
                    ]
                ];
                
                // Save initial progress
                set_transient(self::BATCH_PROGRESS_KEY, $progress, HOUR_IN_SECONDS);
            }
            
            // Calculate batch range
            $batch_number = $progress['batch_number'];
            $offset = $batch_number * self::BATCH_SIZE;
            $batch_ids = array_slice($progress['subscription_ids'], $offset, self::BATCH_SIZE);
            
            if (empty($batch_ids)) {
                // All batches complete
                delete_transient(self::BATCH_PROGRESS_KEY);
                Helper::getInstance()->debug('=== ALL BATCHES COMPLETE ===');
                return array_merge($progress['report'], ['batch_complete' => true]);
            }
            
            Helper::getInstance()->debug(sprintf(
                'Processing batch %d: subscriptions %d-%d of %d',
                $batch_number + 1,
                $offset + 1,
                min($offset + self::BATCH_SIZE, $progress['total']),
                $progress['total']
            ));
            
            // Load subscriptions for this batch
            $subscriptions = [];
            foreach ($batch_ids as $subscription_id) {
                $subscription = wcs_get_subscription($subscription_id);
                if ($subscription) {
                    $subscriptions[] = $subscription;
                }
            }

            // Use existing report from progress
            $report = $progress['report'];

            foreach ($subscriptions as $subscription) {
            $subscription_id = $subscription->get_id();
            $status = $subscription->get_status();
            $report['total']++;

            // Track by status
            if (!isset($report['by_status'][$status])) {
                $report['by_status'][$status] = [
                    'total' => 0,
                    'updated' => 0,
                    'already_manual' => 0,
                    'cancelled_legacy' => 0,
                    'failed' => 0
                ];
            }
            $report['by_status'][$status]['total']++;

            // Check if subscription has legacy products
            $has_legacy = static::hasLegacyProducts($subscription);
            
            // Check current state
            $before = $subscription->get_requires_manual_renewal();
            $db_value_before = $subscription->get_meta('_requires_manual_renewal', true);
            
            Helper::getInstance()->debug(sprintf(
                'Subscription #%d (Status: %s) - Before: requires_manual=%s, meta=%s, has_legacy=%s',
                $subscription_id,
                $status,
                $before ? 'true' : 'false',
                $db_value_before,
                $has_legacy ? 'true' : 'false'
            ));

            // If subscription has legacy products and is active/on-hold, cancel it
            if ($has_legacy && in_array($status, ['active', 'on-hold'])) {
                try {
                    // First ensure manual renewal is set (safeguard)
                    $subscription->set_requires_manual_renewal(true);
                    
                    // If subscription is on-hold, we need to activate it first
                    // WooCommerce doesn't allow direct change from on-hold to pending-cancel
                    if ($status === 'on-hold') {
                        // Suppress on-hold activation emails
                        add_filter('woocommerce_email_enabled_customer_on_hold_subscription', '__return_false', 999);
                        try {
                            $subscription->update_status('active', 'Activating to allow cancellation of legacy product');
                            $subscription->save();
                        } finally {
                            remove_filter('woocommerce_email_enabled_customer_on_hold_subscription', '__return_false', 999);
                        }
                    }
                    
                    // Then cancel the subscription
                    $subscription->update_status('pending-cancel', 'Legacy product - subscription cancelled to prevent renewal at old pricing');
                    $subscription->save();
                    
                    $report['cancelled_legacy']++;
                    $report['by_status'][$status]['cancelled_legacy']++;
                    $report['cancelled_ids'][] = $subscription_id;
                    
                    Helper::getInstance()->info("Subscription #{$subscription_id} - ✓ Cancelled (legacy product), manual renewal enforced");
                    continue;
                    
                } catch (\Exception $e) {
                    $report['failed']++;
                    $report['by_status'][$status]['failed']++;
                    $report['failed_ids'][] = $subscription_id;
                    Helper::getInstance()->error("Subscription #{$subscription_id} - ✗ Exception cancelling legacy subscription: " . $e->getMessage());
                    continue;
                }
            }

            // For non-legacy subscriptions, just ensure manual renewal is set
            if ($before === true) {
                $report['already_manual']++;
                $report['by_status'][$status]['already_manual']++;
                Helper::getInstance()->debug("Subscription #{$subscription_id} - Already set to manual renewal, skipping");
                continue;
            }

            // Update to require manual renewal
            try {
                $subscription->set_requires_manual_renewal(true);
                $subscription->save();

                // Verify it saved (use existing object, no need to reload from database)
                $after = $subscription->get_requires_manual_renewal();
                $db_value_after = $subscription->get_meta('_requires_manual_renewal', true);

                Helper::getInstance()->debug(sprintf(
                    'Subscription #%d - After: requires_manual=%s, meta=%s',
                    $subscription_id,
                    $after ? 'true' : 'false',
                    $db_value_after
                ));

                if ($after === true && ($db_value_after === 'true' || $db_value_after === true)) {
                    $report['updated']++;
                    $report['by_status'][$status]['updated']++;
                    $report['updated_ids'][] = $subscription_id;
                    Helper::getInstance()->debug("Subscription #{$subscription_id} - ✓ Successfully updated");
                } else {
                    $report['failed']++;
                    $report['by_status'][$status]['failed']++;
                    $report['failed_ids'][] = $subscription_id;
                    Helper::getInstance()->debug("Subscription #{$subscription_id} - ✗ FAILED to update properly (after={$after}, meta={$db_value_after})");
                }
            } catch (\Exception $e) {
                $report['failed']++;
                $report['by_status'][$status]['failed']++;
                $report['failed_ids'][] = $subscription_id;
                Helper::getInstance()->debug("Subscription #{$subscription_id} - ✗ Exception: " . $e->getMessage());
            }
            }

            // Update progress
            $progress['processed'] += count($batch_ids);
            $progress['batch_number']++;
            $progress['report'] = $report;
            
            // Check if more batches remain
            $remaining = $progress['total'] - $progress['processed'];
            $batch_complete = ($remaining <= 0);
            
            if ($batch_complete) {
                // All batches complete - clean up
                delete_transient(self::BATCH_PROGRESS_KEY);
                Helper::getInstance()->debug('=== ALL BATCHES COMPLETE ===');
            } else {
                // Save progress for next batch
                set_transient(self::BATCH_PROGRESS_KEY, $progress, HOUR_IN_SECONDS);
                Helper::getInstance()->debug(sprintf('=== BATCH %d COMPLETE - %d remaining ===', $batch_number, $remaining));
            }
            
            Helper::getInstance()->debug('Total processed: ' . $progress['processed'] . ' / ' . $progress['total']);
            Helper::getInstance()->debug('Updated: ' . $report['updated']);
            Helper::getInstance()->debug('Already Manual: ' . $report['already_manual']);
            Helper::getInstance()->debug('Cancelled Legacy: ' . $report['cancelled_legacy']);
            Helper::getInstance()->debug('Failed: ' . $report['failed']);
            Helper::getInstance()->debug('By Status: ' . print_r($report['by_status'], true));
            
            if (!empty($report['cancelled_ids'])) {
                Helper::getInstance()->debug('Cancelled Legacy IDs: ' . implode(', ', $report['cancelled_ids']));
            }
            
            if (!empty($report['failed_ids'])) {
                Helper::getInstance()->debug('Failed IDs: ' . implode(', ', $report['failed_ids']));
            }

            // Return report with batch status
            return array_merge($report, [
                'batch_complete' => $batch_complete,
                'batch_number' => $batch_number,
                'total_batches' => ceil($progress['total'] / self::BATCH_SIZE),
                'processed' => $progress['processed'],
                'total' => $progress['total'],
                'remaining' => max(0, $progress['total'] - $progress['processed'])
            ]);
        } finally {
            // Always remove email suppression filters, even if there's an error
            remove_filter('woocommerce_email_enabled_cancelled_subscription', '__return_false', 999);
            remove_filter('woocommerce_email_enabled_customer_cancelled_subscription', '__return_false', 999);
            remove_filter('woocommerce_email_enabled_customer_on_hold_subscription', '__return_false', 999);
        }
    }
    
    /**
     * Get one-time membership status for a user
     * 
     * @param int $user_id User ID
     * @return array|null Membership status data or null if not found/expired
     */
    private static function getOneTimeMembershipStatus(int $user_id): ?array {
        Helper::getInstance()->debug('🔍 Getting one-time membership status', ['user_id' => $user_id]);
        
        // PERFORMANCE FIX: Batch get_user_meta() calls - single query instead of 4 separate queries
        // Clear cache before reading to ensure we get the latest value
        wp_cache_delete($user_id, 'user_meta');
        $all_meta = get_user_meta($user_id);
        
        // Extract needed meta values from batched result
        $subscription_status = $all_meta['user-subscription-status'][0] ?? null;
        $renewal_timestamp = $all_meta['user-membership-renewal-date'][0] ?? null;
        $start_timestamp = $all_meta['user-membership-start-date'][0] ?? null;
        $membership_level = $all_meta['user-membership-type'][0] ?? null;
        
        // Double-check by reading directly from database if value seems suspicious
        // (e.g., if it's a role name like "Teacher" instead of a membership level)
        $suspicious_values = ['Teacher', 'Board Member', 'VIP', 'Member']; // Role labels, not membership levels
        if (in_array($membership_level, $suspicious_values)) {
            global $wpdb;
            $direct_db_value = $wpdb->get_var($wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = 'user-membership-type' ORDER BY umeta_id DESC LIMIT 1",
                $user_id
            ));
            
            Helper::getInstance()->warning('⚠️ SubscriptionRenewalManager: Suspicious membership level detected', [
                'user_id' => $user_id,
                'cached_value' => $membership_level,
                'direct_db_value' => $direct_db_value,
                'note' => 'Value looks like a role label, not a membership level. Using direct DB value if different.'
            ]);
            
            // Use direct DB value if it's different and looks more like a membership level
            if ($direct_db_value && $direct_db_value !== $membership_level) {
                $membership_level = $direct_db_value;
                Helper::getInstance()->debug('✅ SubscriptionRenewalManager: Using direct DB value', [
                    'user_id' => $user_id,
                    'corrected_value' => $membership_level
                ]);
            }
        }
        
        Helper::getInstance()->debug('📊 User meta values', [
            'user_id' => $user_id,
            'subscription_status' => $subscription_status,
            'renewal_timestamp' => $renewal_timestamp,
            'start_timestamp' => $start_timestamp,
            'membership_level' => $membership_level,
            'renewal_date_formatted' => $renewal_timestamp ? date('Y-m-d H:i:s', $renewal_timestamp) : 'not set',
            'start_date_formatted' => $start_timestamp ? date('Y-m-d H:i:s', $start_timestamp) : 'not set',
            'cache_cleared' => true
        ]);
        
        // Only process one-time memberships
        if ($subscription_status !== 'one-time') {
            Helper::getInstance()->debug('❌ Not a one-time membership', [
                'user_id' => $user_id,
                'subscription_status' => $subscription_status,
                'expected' => 'one-time'
            ]);
            return null;
        }
        
        if (!$renewal_timestamp) {
            Helper::getInstance()->debug('❌ No renewal timestamp found', ['user_id' => $user_id]);
            return null;
        }
        
        // Check if membership is still active
        $now = current_time('timestamp');
        $is_active = $renewal_timestamp > $now;
        
        Helper::getInstance()->debug('⏰ Membership expiration check', [
            'user_id' => $user_id,
            'now' => date('Y-m-d H:i:s', $now),
            'renewal_date' => date('Y-m-d H:i:s', $renewal_timestamp),
            'is_active' => $is_active,
            'seconds_remaining' => $renewal_timestamp - $now
        ]);
        
        // Calculate days remaining (can be negative for expired memberships)
        $days_remaining = ceil(($renewal_timestamp - $now) / DAY_IN_SECONDS);
        
        Helper::getInstance()->debug('📅 Days remaining calculated', [
            'user_id' => $user_id,
            'days_remaining' => $days_remaining
        ]);
        
        // Get last membership order for product name
        $product_name = static::getLastMembershipProductName($user_id);
        
        Helper::getInstance()->debug('🎫 Product name retrieved', [
            'user_id' => $user_id,
            'product_name' => $product_name
        ]);
        
        // Get user roles (ui_teacher, ui_board, ui_vip, etc.)
        $user_roles = static::getUserRoles($user_id);
        
        $status_data = [
            'user_id' => $user_id,
            'membership_level' => $membership_level ?: 'Member',
            'product_name' => $product_name,
            'start_date' => $start_timestamp ? date('F j, Y', $start_timestamp) : 'Unknown',
            'renewal_date' => date('F j, Y', $renewal_timestamp),
            'days_remaining' => $days_remaining,
            'is_active' => $is_active,
            'status' => !$is_active ? 'expired' : ($days_remaining <= 30 ? 'expiring_soon' : 'active'),
            'roles' => $user_roles
        ];
        
        Helper::getInstance()->debug('✅ One-time membership status compiled', [
            'user_id' => $user_id,
            'status_data' => $status_data
        ]);
        
        return $status_data;
    }
    
    /**
     * Get the last membership product name from user's orders
     * 
     * @param int $user_id User ID
     * @return string Product name or default
     */
    private static function getLastMembershipProductName(int $user_id): string {
        Helper::getInstance()->debug('🔍 Getting last membership product name', ['user_id' => $user_id]);
        
        if (!function_exists('wc_get_orders')) {
            Helper::getInstance()->debug('⚠️ WooCommerce not available, returning default membership name');
            return 'Membership';
        }
        
        // MEMORY FIX: Limit to 50 most recent orders instead of loading ALL orders
        // This prevents memory exhaustion for users with hundreds/thousands of orders
        $args = [
            'customer_id' => $user_id,
            'limit' => 50, // Changed from -1 to prevent memory exhaustion
            'status' => ['completed', 'processing'],
            'orderby' => 'date',
            'order' => 'DESC'
        ];
        
        $orders = wc_get_orders($args);
        
        Helper::getInstance()->debug('📦 Orders found', [
            'user_id' => $user_id,
            'order_count' => count($orders),
            'limit_applied' => 50
        ]);
        
        // MEMORY FIX: Use lightweight database queries instead of loading full product objects
        // This prevents WooCommerce admin settings from loading and avoids memory exhaustion
        global $wpdb;
        
        foreach ($orders as $order) {
            $order_id = $order->get_id();
            
            Helper::getInstance()->debug('🔍 Checking order', [
                'order_id' => $order_id,
                'order_date' => $order->get_date_created()->format('Y-m-d H:i:s')
            ]);
            
            // Get order item IDs for this order (lightweight query)
            $order_item_ids = $wpdb->get_col($wpdb->prepare(
                "SELECT order_item_id 
                 FROM {$wpdb->prefix}woocommerce_order_items 
                 WHERE order_id = %d",
                $order_id
            ));
            
            if (empty($order_item_ids)) {
                continue;
            }
            
            // Check each item's product category without loading full product object
            foreach ($order_item_ids as $item_id) {
                // Get product ID from order item meta (prefer variation_id if exists)
                $product_id = $wpdb->get_var($wpdb->prepare(
                    "SELECT meta_value 
                     FROM {$wpdb->prefix}woocommerce_order_itemmeta 
                     WHERE order_item_id = %d 
                     AND meta_key IN ('_product_id', '_variation_id')
                     ORDER BY CASE WHEN meta_key = '_variation_id' THEN 0 ELSE 1 END
                     LIMIT 1",
                    $item_id
                ));
                
                if (!$product_id) {
                    continue;
                }
                
                // Check if product has 'memberships' category using lightweight term check
                $term_exists = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) 
                     FROM {$wpdb->term_relationships} tr
                     INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                     INNER JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
                     WHERE tr.object_id = %d 
                     AND tt.taxonomy = 'product_cat'
                     AND t.slug = 'memberships'",
                    $product_id
                ));
                
                if ($term_exists > 0) {
                    // Get product name from order item name (lightweight, already stored in order)
                    $product_name = $wpdb->get_var($wpdb->prepare(
                        "SELECT order_item_name 
                         FROM {$wpdb->prefix}woocommerce_order_items 
                         WHERE order_item_id = %d",
                        $item_id
                    ));
                    
                    if ($product_name) {
                        Helper::getInstance()->debug('✅ Found membership product', [
                            'product_name' => $product_name,
                            'order_id' => $order_id,
                            'product_id' => $product_id,
                            'method' => 'lightweight_query'
                        ]);
                        return $product_name;
                    }
                }
            }
        }
        
        Helper::getInstance()->debug('⚠️ No membership product found in orders, using default', [
            'user_id' => $user_id,
            'default' => 'Membership',
            'orders_checked' => count($orders)
        ]);
        
        return 'Membership';
    }
    
    /**
     * Get user roles that are relevant for display (ui_teacher, ui_board, ui_vip, etc.)
     * 
     * @param int $user_id User ID
     * @return array Array of role data with 'slug' and 'label' keys
     */
    private static function getUserRoles(int $user_id): array {
        $user = get_user_by('id', $user_id);
        if (!$user) {
            return [];
        }
        
        // Map of role slugs to display labels
        $role_labels = [
            'ui_teacher' => 'Teacher',
            'ui_board' => 'Board Member',
            'ui_vip' => 'VIP',
            'ui_member' => 'Member',
            'ui_patron_owner' => 'Family Owner',
            'ui_patron_member' => 'Family Member'
        ];
        
        $relevant_roles = [];
        foreach ($user->roles as $role_slug) {
            // Only include UI-specific roles (not WordPress default roles)
            if (isset($role_labels[$role_slug])) {
                $relevant_roles[] = [
                    'slug' => $role_slug,
                    'label' => $role_labels[$role_slug]
                ];
            }
        }
        
        Helper::getInstance()->debug('👤 User roles retrieved', [
            'user_id' => $user_id,
            'all_roles' => $user->roles,
            'relevant_roles' => $relevant_roles
        ]);
        
        return $relevant_roles;
    }
    
    /**
     * Display roles only (when user has roles but no membership/subscription)
     * 
     * @param array $roles Array of role data
     * @param int $user_id User ID
     * @return string HTML output
     */
    private static function displayRolesOnly(array $roles, int $user_id): string {
        $role_labels = [];
        foreach ($roles as $role) {
            $role_labels[] = esc_html($role['label']);
        }
        
        $output = '<div class="lgl-subscription-status">';
        $output .= '<div class="lgl-membership-card status-active">';
        $output .= '<h4>Your Account Status</h4>';
        $output .= '<table class="lgl-membership-details">';
        $output .= '<tr><td>Roles:</td>';
        $output .= '<td><strong>' . implode(', ', $role_labels) . '</strong></td></tr>';
        $output .= '</table>';
        //$output .= '<p class="lgl-mt-15"><em>ℹ️ You have assigned roles but no active membership subscription.</em></p>';
        $output .= '</div>'; // .lgl-membership-card
        $output .= '</div>'; // .lgl-subscription-status
        
        return $output;
    }
    
    /**
     * Get parent family owner ID for a family member
     * 
     * @param int $user_id User ID (family member)
     * @return int|null Parent user ID or null if not a family member
     */
    private static function getParentFamilyOwnerId(int $user_id): ?int {
        // Check if user has ui_patron_member role
        $user = get_user_by('id', $user_id);
        if (!$user || !in_array('ui_patron_member', $user->roles)) {
            return null;
        }
        
        // First, try to get parent ID from user-family-parent meta field
        $parents_json = get_user_meta($user_id, 'user-family-parent', true);
        if ($parents_json) {
            $parents = json_decode($parents_json, true);
            if (is_array($parents) && !empty($parents)) {
                $parent_id = (int) $parents[0];
                if ($parent_id > 0) {
                    Helper::getInstance()->debug('👨‍👩‍👧 Family member parent found via meta', [
                        'family_member_id' => $user_id,
                        'parent_id' => $parent_id
                    ]);
                    return $parent_id;
                }
            }
        }
        
        // Fallback: Check JetEngine relation 24 (family members relationship)
        if (function_exists('jet_engine')) {
            try {
                $relation = \jet_engine()->relations->get_active_relations(24);
                if ($relation) {
                    // Get parents for this child user
                    $parents = $relation->get_parents($user_id, 'ids');
                    if (is_array($parents) && !empty($parents)) {
                        $parent_id = (int) $parents[0];
                        if ($parent_id > 0) {
                            Helper::getInstance()->debug('👨‍👩‍👧 Family member parent found via JetEngine relation', [
                                'family_member_id' => $user_id,
                                'parent_id' => $parent_id,
                                'note' => 'Found via JetEngine relation 24, user-family-parent meta was missing'
                            ]);
                            
                            // Optionally update the meta field for future lookups
                            update_user_meta($user_id, 'user-family-parent', json_encode([$parent_id]));
                            
                            return $parent_id;
                        }
                    }
                }
            } catch (\Exception $e) {
                Helper::getInstance()->debug('⚠️ Error checking JetEngine relation for family member', [
                    'user_id' => $user_id,
                    'error' => $e->getMessage()
                ]);
            }
        }
        
        Helper::getInstance()->debug('⚠️ Family member has no parent meta or JetEngine relation', [
            'user_id' => $user_id,
            'has_meta' => !empty($parents_json),
            'jetengine_available' => function_exists('jet_engine')
        ]);
        
        return null;
    }
    
    /**
     * Get parent family owner's membership status for display to family member
     * 
     * @param int $family_member_id Family member user ID
     * @param int $parent_id Parent family owner user ID
     * @return array|null Parent's membership status data or null
     */
    private static function getParentMembershipStatus(int $family_member_id, int $parent_id): ?array {
        Helper::getInstance()->debug('🔍 Getting parent membership status for family member', [
            'family_member_id' => $family_member_id,
            'parent_id' => $parent_id
        ]);
        
        // First check parent's one-time membership (active only)
        $parent_one_time = static::getOneTimeMembershipStatus($parent_id);
        if ($parent_one_time && !empty($parent_one_time['is_active'])) {
            // Add family member context
            $parent_one_time['is_inherited'] = true;
            $parent_one_time['family_member_id'] = $family_member_id;
            $parent_one_time['parent_id'] = $parent_id;
            
            // Get parent's display name
            $parent_user = get_user_by('id', $parent_id);
            $parent_one_time['parent_name'] = $parent_user ? $parent_user->display_name : 'Family Owner';
            
            Helper::getInstance()->debug('✅ Parent one-time membership found', [
                'family_member_id' => $family_member_id,
                'parent_id' => $parent_id,
                'membership_level' => $parent_one_time['membership_level']
            ]);
            
            return $parent_one_time;
        }
        
        // Check parent's WooCommerce subscriptions
        $parent_subscriptions = wcs_get_users_subscriptions($parent_id);
        
        // MEMORY FIX: Limit parent subscriptions if there are too many
        if (count($parent_subscriptions) > 20) {
            Helper::getInstance()->warning('⚠️ Parent has many subscriptions, limiting check', [
                'parent_id' => $parent_id,
                'family_member_id' => $family_member_id,
                'total_subscriptions' => count($parent_subscriptions),
                'limited_to' => 20
            ]);
            $parent_subscriptions = array_slice($parent_subscriptions, 0, 20);
        }
        
        // PERFORMANCE FIX: Get parent user once before loop instead of inside loop
        $parent_user = get_user_by('id', $parent_id);
        $parent_name = $parent_user ? $parent_user->display_name : 'Family Owner';
        
        if (!empty($parent_subscriptions)) {
            // Find first active subscription
            foreach ($parent_subscriptions as $subscription) {
                $status = $subscription->get_status();
                if (in_array($status, ['active', 'on-hold', 'pending', 'pending-cancel'])) {
                    // Build status data from subscription
                    $next_payment = $subscription->get_date('next_payment');
                    $start_date = $subscription->get_date('start');
                    $items = $subscription->get_items();
                    $item_names = [];
                    foreach ($items as $item) {
                        $item_names[] = $item->get_name();
                    }
                    
                    // Calculate days remaining if we have a next payment date
                    $days_remaining = null;
                    $status_display = 'active';
                    if ($next_payment) {
                        $now = current_time('timestamp');
                        $renewal_timestamp = strtotime($next_payment);
                        $days_remaining = ceil(($renewal_timestamp - $now) / DAY_IN_SECONDS);
                        if ($days_remaining <= 30) {
                            $status_display = 'expiring_soon';
                        }
                    }
                    
                    return [
                        'is_inherited' => true,
                        'family_member_id' => $family_member_id,
                        'parent_id' => $parent_id,
                        'parent_name' => $parent_name,
                        'membership_level' => implode(', ', $item_names),
                        'product_name' => implode(', ', $item_names),
                        'status' => $status_display,
                        'start_date' => $start_date ? date('F j, Y', strtotime($start_date)) : 'Unknown',
                        'renewal_date' => $next_payment ? date('F j, Y', strtotime($next_payment)) : 'N/A',
                        'days_remaining' => $days_remaining,
                        'is_subscription' => true,
                        'subscription_id' => $subscription->get_id()
                    ];
                }
            }
        }
        
        Helper::getInstance()->debug('❌ No active parent membership found', [
            'family_member_id' => $family_member_id,
            'parent_id' => $parent_id
        ]);
        
        return null;
    }
    
    /**
     * Display inherited membership status (family member viewing parent's membership)
     * 
     * @param array $status Parent's membership status data
     * @return string HTML output
     */
    private static function displayInheritedMembershipStatus(array $status): string {
        $status_class = isset($status['status']) && $status['status'] === 'expiring_soon' ? 'status-expiring-soon' : 'status-active';
        $status_badge = isset($status['status']) && $status['status'] === 'expiring_soon' ? 'expiring-soon' : 'active';
        $status_text = isset($status['status']) && $status['status'] === 'expiring_soon' ? 'EXPIRING SOON' : 'ACTIVE';
        
        $output = '<div class="lgl-subscription-status">';
        
        $output .= '<div class="lgl-membership-card ' . $status_class . '">';
        $output .= '<div style="background: #e3f2fd; padding: 10px; margin-bottom: 15px; border-left: 4px solid #2196f3; border-radius: 4px;">';
        $output .= '<strong>👨‍👩‍👧 Family Membership</strong><br>';
        $output .= '<span style="font-size: 0.9em;">Your membership is linked to <strong>' . esc_html($status['parent_name']) . '</strong>\'s account.</span>';
        $output .= '</div>';
        
        $output .= '<table class="lgl-membership-details">';
        
        // Status
        $output .= '<tr><td>Status:</td>';
        $output .= '<td><span class="lgl-status-badge ' . $status_badge . '">' . $status_text . '</span></td></tr>';
        
        // Membership Level
        if (!empty($status['membership_level'])) {
            $output .= '<tr><td>Membership Level:</td>';
            $output .= '<td>' . esc_html($status['membership_level']) . '</td></tr>';
        }
        
        // Family Owner Name
        if (!empty($status['parent_name'])) {
            $output .= '<tr><td>Family Owner:</td>';
            $output .= '<td><strong>' . esc_html($status['parent_name']) . '</strong></td></tr>';
        }
        
        // User Roles (if available - from parent)
        if (!empty($status['roles']) && is_array($status['roles'])) {
            $role_labels = [];
            foreach ($status['roles'] as $role) {
                $role_labels[] = esc_html($role['label']);
            }
            if (!empty($role_labels)) {
                $output .= '<tr><td>Roles:</td>';
                $output .= '<td><strong>' . implode(', ', $role_labels) . '</strong></td></tr>';
            }
        }
        
        // Start Date (always show, like regular membership)
        $output .= '<tr><td>Member Since:</td>';
        $output .= '<td>' . esc_html($status['start_date'] ?? 'Unknown') . '</td></tr>';
        
        // Renewal Date (always show, like regular membership)
        $output .= '<tr><td>Renewal Date:</td>';
        $output .= '<td><strong>' . esc_html($status['renewal_date'] ?? 'N/A') . '</strong></td></tr>';
        
        // Days Remaining (always show if available, like regular membership)
        if (isset($status['days_remaining'])) {
            $days_class = $status['days_remaining'] <= 30 ? 'lgl-text-danger' : 'lgl-text-success';
            $output .= '<tr><td>Days Remaining:</td>';
            $output .= '<td><strong class="' . $days_class . '">' . $status['days_remaining'] . ' days</strong></td></tr>';
        } else {
            // Show N/A if days remaining not available (for subscriptions without next payment)
            $output .= '<tr><td>Days Remaining:</td>';
            $output .= '<td><strong>N/A</strong></td></tr>';
        }
        
        // Renewal Type
        $output .= '<tr><td>Renewal Type:</td>';
        $output .= '<td><strong class="lgl-text-success">Manual Renewal Required</strong></td></tr>';
        
        $output .= '</table>';
        
        // Expiring soon warning
        if (isset($status['status']) && $status['status'] === 'expiring_soon') {
            $output .= '<div class="lgl-expiration-warning">';
            $output .= '<strong>⚠️ The family membership expires soon!</strong>';
            $output .= '<span>Please contact ' . esc_html($status['parent_name']) . ' to renew.</span>';
            $output .= '</div>';
        }
        
        // Note about family membership
        $output .= '<p class="lgl-mt-15" style="font-size: 0.9em; color: #666; font-style: italic;">';
        $output .= 'ℹ️ As a family member, your access is linked to the family owner\'s membership. ';
        $output .= 'Contact ' . esc_html($status['parent_name']) . ' for membership management.';
        $output .= '</p>';
        
        $output .= '</div>'; // .lgl-membership-card
        $output .= '</div>'; // .lgl-subscription-status
        
        return $output;
    }
    
    /**
     * Display one-time membership status
     * 
     * @param array $status Membership status data
     * @return string HTML output
     */
    private static function displayOneTimeMembershipStatus(array $status): string {
        $is_expired = isset($status['status']) && $status['status'] === 'expired';
        $is_expiring_soon = isset($status['status']) && $status['status'] === 'expiring_soon';
        $status_class = $is_expired ? 'status-expired' : ($is_expiring_soon ? 'status-expiring-soon' : 'status-active');
        $status_badge = $is_expired ? 'expired' : ($is_expiring_soon ? 'expiring-soon' : 'active');
        $status_text = $is_expired ? 'EXPIRED' : ($is_expiring_soon ? 'EXPIRING SOON' : 'ACTIVE');
        
        $output = '<div class="lgl-subscription-status">';
        
        $output .= '<div class="lgl-membership-card ' . $status_class . '">';
        // $output .= '<h4>' . esc_html($status['product_name']) . '</h4>';
        
        $output .= '<table class="lgl-membership-details">';
        
        // Status
        $output .= '<tr><td>Status:</td>';
        $output .= '<td><span class="lgl-status-badge ' . $status_badge . '">' . $status_text . '</span></td></tr>';
        
        // Membership Level
        if (!empty($status['membership_level'])) {
            $output .= '<tr><td>Membership Level:</td>';
            $output .= '<td>' . esc_html($status['membership_level']) . '</td></tr>';
        }
        
        // User Roles (ui_teacher, ui_board, ui_vip, etc.)
        if (!empty($status['roles']) && is_array($status['roles'])) {
            $role_labels = [];
            foreach ($status['roles'] as $role) {
                $role_labels[] = esc_html($role['label']);
            }
            if (!empty($role_labels)) {
                $output .= '<tr><td>Roles:</td>';
                $output .= '<td><strong>' . implode(', ', $role_labels) . '</strong></td></tr>';
            }
        }
        
        // Start Date
        $output .= '<tr><td>Member Since:</td>';
        $output .= '<td>' . esc_html($status['start_date']) . '</td></tr>';
        
        // Renewal Date
        $output .= '<tr><td>Renewal Date:</td>';
        $output .= '<td><strong>' . esc_html($status['renewal_date']) . '</strong></td></tr>';
        
        // Days Remaining
        $days_remaining = (int) ($status['days_remaining'] ?? 0);
        $days_class = $days_remaining <= 30 ? 'lgl-text-danger' : 'lgl-text-success';
        $output .= '<tr><td>Days Remaining:</td>';
        if ($is_expired) {
            $output .= '<td><strong class="lgl-text-danger">Expired</strong></td></tr>';
        } else {
            $output .= '<td><strong class="' . $days_class . '">' . $days_remaining . ' days</strong></td></tr>';
        }
        
        // Renewal Type
        $output .= '<tr><td>Renewal Type:</td>';
        $output .= '<td><strong class="lgl-text-success">Manual Renewal Required</strong></td></tr>';
        
        $output .= '</table>';
        
        // Expiring soon warning
        if ($is_expired) {
            $output .= '<div class="lgl-expiration-warning">';
            $output .= '<strong>❌ Your membership has expired.</strong>';
            $output .= '<span>Renew to restore your member benefits.</span>';
            $output .= '</div>';
        } elseif ($is_expiring_soon) {
            $output .= '<div class="lgl-expiration-warning">';
            $output .= '<strong>⚠️ Your membership expires soon!</strong>';
            $output .= '<span>Renew now to maintain your member benefits.</span>';
            $output .= '</div>';
        }
        
        // Manual renewal upgrade message - ONLY show for legacy memberships
        // Check if this is a legacy membership (not a new membership product)
        $membership_level = $status['membership_level'] ?? '';
        $product_name = $status['product_name'] ?? '';
        
        // NEW membership product names (2025+) - these are NOT legacy
        $new_membership_names = [
            'Gateway Member',
            'Crossroads Collective',
            'World Horizon Patron',
            'Family Member'
        ];
        
        // LEGACY membership names
        $legacy_membership_names = [
            'Membership - Individual',
            'Membership - Family',
            'Membership - Legacy',
            'Daily Membership',
            'Member', // Legacy name (new name is "Gateway Member")
            'Supporter', // Legacy name (new name is "Crossroads Collective")
            'Patron' // Legacy name (new name is "World Horizon Patron")
        ];
        
        $is_legacy_membership = false;
        $is_new_membership = false;
        
        // PRIORITY 1: Check membership_level first - if it matches a NEW membership, it's NOT legacy
        foreach ($new_membership_names as $new_name) {
            if (stripos($membership_level, $new_name) !== false) {
                // This is a NEW membership, NOT legacy - exit early
                $is_new_membership = true;
                $is_legacy_membership = false;
                Helper::getInstance()->debug('New one-time membership detected (not legacy)', [
                    'membership_level' => $membership_level,
                    'product_name' => $product_name,
                    'new_membership_match' => $new_name
                ]);
                break;
            }
        }
        
        // PRIORITY 2: Only check for legacy if membership_level didn't match a new product
        // Check membership_level first, then product_name as fallback (but only if membership_level doesn't match new products)
        // This prevents false positives where product_name is "Membership" (generic) but membership_level is "Crossroads Collective" (new)
        if (!$is_new_membership) {
            // First check membership_level if it's not empty
            if (!empty($membership_level)) {
                foreach ($legacy_membership_names as $legacy_name) {
                    if (stripos($membership_level, $legacy_name) !== false) {
                        $is_legacy_membership = true;
                        Helper::getInstance()->debug('Legacy one-time membership detected (from membership_level)', [
                            'membership_level' => $membership_level,
                            'product_name' => $product_name,
                            'legacy_match' => $legacy_name
                        ]);
                        break;
                    }
                }
            }
            
            // If membership_level didn't match legacy, check product_name as fallback
            // But only if membership_level is empty or doesn't match new products
            // This handles cases where membership_level might be empty but product_name has the legacy name
            if (!$is_legacy_membership && !empty($product_name)) {
                foreach ($legacy_membership_names as $legacy_name) {
                    // Skip checking "Member" against generic "Membership" - too broad
                    if ($legacy_name === 'Member' && stripos($product_name, 'Membership') !== false) {
                        // This is likely a generic "Membership" fallback, not a legacy "Member" product
                        // Only match if product_name is exactly "Member" or starts with "Member " (not "Membership")
                        if (stripos($product_name, 'Member') === 0 && stripos($product_name, 'Membership') === false) {
                            $is_legacy_membership = true;
                            Helper::getInstance()->debug('Legacy one-time membership detected (from product_name - Member)', [
                                'membership_level' => $membership_level,
                                'product_name' => $product_name,
                                'legacy_match' => $legacy_name
                            ]);
                            break;
                        }
                    } elseif (stripos($product_name, $legacy_name) !== false) {
                        $is_legacy_membership = true;
                        Helper::getInstance()->debug('Legacy one-time membership detected (from product_name)', [
                            'membership_level' => $membership_level,
                            'product_name' => $product_name,
                            'legacy_match' => $legacy_name
                        ]);
                        break;
                    }
                }
            }
        }
        
        // Only show upgrade notice for legacy memberships
        if ($is_legacy_membership) {
            $membership_url = home_url('/membership');
            $output .= '<div class="lgl-mt-15" style="padding: 15px; background: #fff3cd; border-left: 4px solid #ffc107; border-radius: 4px; margin-top: 15px;">';
            $output .= '<strong>🔄 Upgrade to Our New Membership System</strong><br>';
            $output .= '<p style="margin: 10px 0 0 0; font-size: 0.95em;">Your current membership requires manual renewal. ';
            $output .= 'Switch to our new membership products for a better experience and automatic renewal options.</p>';
            $output .= '<p class="lgl-mt-15" style="margin-top: 15px;"><a href="' . esc_url($membership_url) . '" class="lgl-btn" style="background: #007bff; color: white; padding: 10px 20px; text-decoration: none; border-radius: 4px; display: inline-block;">View New Membership Options →</a></p>';
            $output .= '</div>';
        }
        
        $output .= '</div>'; // .lgl-membership-card
        $output .= '</div>'; // .lgl-subscription-status
        
        return $output;
    }
    
    /**
     * Display manual renewal status for current user with enhanced features
     * 
     * @param array $atts Shortcode attributes
     * @return string HTML output
     */
    public static function displayManualRenewalStatus(array $atts = []): string {
        // Get shortcode attributes
        $atts = shortcode_atts([
            'show_all' => 'no'
        ], $atts);
        
        // Get the current user ID
        $user_id = get_current_user_id();
        
        // PERFORMANCE FIX: Early exit if not logged in to prevent any WooCommerce loading
        if (!$user_id) {
            return '<div class="lgl-status-notice warning">
                    ⚠️ <strong>User not logged in</strong></div>';
        }
        
        Helper::getInstance()->debug('🔍 SubscriptionRenewalManager: displayManualRenewalStatus() called', [
            'user_id' => $user_id,
            'show_all' => $atts['show_all']
        ]);
        
        // PERFORMANCE FIX: Prevent WooCommerce admin settings from loading on frontend
        // Use lightweight check first to avoid loading full subscription objects if not needed
        if (!is_admin()) {
            // Quick check without loading full subscription objects
            global $wpdb;
            $subscription_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts} 
                 WHERE post_type = 'shop_subscription' 
                 AND post_author = %d 
                 AND post_status IN ('wc-active', 'wc-on-hold', 'wc-pending', 'wc-pending-cancel')",
                $user_id
            ));
            
        // If no subscriptions, check one-time membership and return early
            if ($subscription_count === 0) {
                $one_time_status = static::getOneTimeMembershipStatus($user_id);
                if ($one_time_status) {
                    return static::displayOneTimeMembershipStatus($one_time_status);
                }
                
                // Check user roles
                $user_roles = static::getUserRoles($user_id);
                if (!empty($user_roles)) {
                    return static::displayRolesOnly($user_roles, $user_id);
                }
                
                return '<div class="lgl-status-notice success">
                        ℹ️ <strong>No active membership found</strong> for user ID: ' . $user_id . '</div>';
            }
        }

        // PRIORITY CHECK 1: Check if user is a family member and get parent's membership
        Helper::getInstance()->debug('🔍 Checking if user is a family member (highest priority)', [
            'user_id' => $user_id
        ]);
        
        $parent_id = static::getParentFamilyOwnerId($user_id);
        if ($parent_id) {
            $parent_membership = static::getParentMembershipStatus($user_id, $parent_id);
            if ($parent_membership) {
                Helper::getInstance()->debug('✅ Family member - displaying parent membership', [
                    'family_member_id' => $user_id,
                    'parent_id' => $parent_id,
                    'parent_name' => $parent_membership['parent_name'] ?? 'Unknown'
                ]);
                return static::displayInheritedMembershipStatus($parent_membership);
            } else {
                Helper::getInstance()->debug('⚠️ Family member but parent has no active membership', [
                    'family_member_id' => $user_id,
                    'parent_id' => $parent_id
                ]);
            }
        }
        
        // Get ALL subscriptions for the current user
        $all_subscriptions = wcs_get_users_subscriptions($user_id);
        
        // MEMORY FIX: Limit subscriptions if there are too many
        // Most users won't have more than 10 subscriptions, but some might have many
        if (count($all_subscriptions) > 20) {
            Helper::getInstance()->warning('⚠️ User has many subscriptions, limiting display', [
                'user_id' => $user_id,
                'total_subscriptions' => count($all_subscriptions),
                'limited_to' => 20
            ]);
            // Only process first 20 subscriptions to prevent memory issues
            $all_subscriptions = array_slice($all_subscriptions, 0, 20);
        }
        
        Helper::getInstance()->debug('📊 WC Subscriptions check', [
            'user_id' => $user_id,
            'subscription_count' => count($all_subscriptions),
            'has_subscriptions' => !empty($all_subscriptions)
        ]);

        // PRIORITY CHECK 2: Check for one-time membership (takes priority over WC subscriptions)
        Helper::getInstance()->debug('🔍 Checking for one-time membership (priority check)', [
            'user_id' => $user_id
        ]);
        
        $one_time_status = static::getOneTimeMembershipStatus($user_id);
        
        Helper::getInstance()->debug('📋 One-time membership status result', [
            'user_id' => $user_id,
            'status_found' => !is_null($one_time_status),
            'status_data' => $one_time_status
        ]);
        
        // If one-time membership exists:
        // - active/expiring: show one-time status and hide WC subscriptions
        // - expired: only show it when there are no WC subscriptions (avoid hiding active subscriptions)
        if ($one_time_status && (!empty($one_time_status['is_active']) || empty($all_subscriptions))) {
            Helper::getInstance()->debug('✅ One-time membership found - displaying it (hiding any WC subscriptions)', [
                'user_id' => $user_id,
                'membership_level' => $one_time_status['membership_level'],
                'days_remaining' => $one_time_status['days_remaining'],
                'wc_subscriptions_hidden' => count($all_subscriptions)
            ]);
            return static::displayOneTimeMembershipStatus($one_time_status);
        }
        
        // No one-time membership - proceed to show WC subscriptions if they exist
        Helper::getInstance()->debug('⏭️ No one-time membership found, proceeding to WC subscriptions', [
            'user_id' => $user_id
        ]);
        
        // Check for user roles even if no membership/subscription found
        $user_roles = static::getUserRoles($user_id);
        
        if (empty($all_subscriptions)) {
            Helper::getInstance()->debug('❌ No WC subscriptions or one-time membership found', ['user_id' => $user_id]);
            
            // If user has roles, display them even without membership
            if (!empty($user_roles)) {
                return static::displayRolesOnly($user_roles, $user_id);
            }
            
            return '<div class="lgl-status-notice success">
                    ℹ️ <strong>No active membership found</strong> for user ID: ' . $user_id . '</div>';
        }

        // Filter subscriptions based on show_all parameter
        $subscriptions = [];
        $hidden_count = 0;
        
        Helper::getInstance()->debug('🔍 Filtering subscriptions for display', [
            'user_id' => $user_id,
            'total_subscriptions' => count($all_subscriptions),
            'show_all' => $atts['show_all']
        ]);
        
        foreach ($all_subscriptions as $subscription) {
            $status = $subscription->get_status();
            
            Helper::getInstance()->debug('🔍 Checking subscription for display', [
                'subscription_id' => $subscription->get_id(),
                'status' => $status
            ]);
            
            // Always exclude trash
            if ($status === 'trash') {
                $hidden_count++;
                Helper::getInstance()->debug('❌ Subscription filtered out (trash)', [
                    'subscription_id' => $subscription->get_id()
                ]);
                continue;
            }
            
            // If show_all is not enabled, only show active and on-hold
            if ($atts['show_all'] !== 'yes') {
                if (!in_array($status, ['active', 'on-hold', 'pending', 'pending-cancel'])) {
                    $hidden_count++;
                    Helper::getInstance()->debug('❌ Subscription filtered out (status not in allowed list)', [
                        'subscription_id' => $subscription->get_id(),
                        'status' => $status,
                        'allowed_statuses' => ['active', 'on-hold', 'pending', 'pending-cancel']
                    ]);
                    continue;
                }
            }
            
            Helper::getInstance()->debug('✅ Subscription included for display', [
                'subscription_id' => $subscription->get_id(),
                'status' => $status
            ]);
            $subscriptions[] = $subscription;
        }
        
        Helper::getInstance()->debug('📊 Subscription filtering complete', [
            'user_id' => $user_id,
            'subscriptions_to_display' => count($subscriptions),
            'hidden_count' => $hidden_count
        ]);

        if (empty($subscriptions)) {
            Helper::getInstance()->debug('⚠️ All WC subscriptions filtered out - no active subscriptions to display', [
                'user_id' => $user_id,
                'total_subscriptions' => count($all_subscriptions),
                'hidden_count' => $hidden_count
            ]);
            
            // Note: One-time membership was already checked at priority level above
            $message = '<div class="lgl-status-notice success">';
            $message .= 'ℹ️ <strong>No active memberships found</strong>';
            if ($hidden_count > 0) {
                $message .= '<p class="lgl-text-muted lgl-mt-10">You have ' . $hidden_count . ' inactive membership(s) that are not displayed.</p>';
            }
            $message .= '</div>';
            return $message;
        }

        // Build comprehensive output - Membership-focused display
        $output = '<div class="lgl-subscription-status">';
        $output .= '<h3>👤 Your Membership Status</h3>';
        
        // Display user roles if they exist
        if (!empty($user_roles)) {
            $role_labels = [];
            foreach ($user_roles as $role) {
                $role_labels[] = esc_html($role['label']);
            }
            if (!empty($role_labels)) {
                $output .= '<p class="lgl-summary-stats"><strong>Your Roles:</strong> ' . implode(', ', $role_labels) . '</p>';
            }
        }
        
        if ($hidden_count > 0 && $atts['show_all'] !== 'yes') {
            $output .= '<p class="lgl-hidden-info" style="font-size: 0.9em; color: #666;">' . $hidden_count . ' inactive membership(s) hidden</p>';
        } else {
            $output .= '<div class="lgl-mb-20"></div>';
        }

        // PERFORMANCE FIX: Cache subscription items to avoid multiple get_items() calls
        $subscription_items_cache = [];
        
        // Check if user has any active new (non-legacy) subscriptions
        // If they do, don't show upgrade notice even for legacy subscriptions
        $has_active_new_subscription = false;
        foreach ($subscriptions as $subscription) {
            $sub_status = $subscription->get_status();
            // Only check active/on-hold subscriptions (not pending-cancel)
            if (in_array($sub_status, ['active', 'on-hold'])) {
                $is_legacy = static::hasLegacyProducts($subscription);
                if (!$is_legacy) {
                    $has_active_new_subscription = true;
                    Helper::getInstance()->debug('✅ Found active new (non-legacy) subscription - upgrade notice will be suppressed', [
                        'subscription_id' => $subscription->get_id(),
                        'status' => $sub_status,
                        'is_legacy' => $is_legacy
                    ]);
                    break;
                }
            }
        }
        
        foreach ($subscriptions as $subscription) {
            $subscription_id = $subscription->get_id();
            $status = $subscription->get_status();
            $requires_manual_renewal = $subscription->get_requires_manual_renewal();
            
            // Get membership dates
            $start_date = $subscription->get_date('start');
            $next_payment = $subscription->get_date('next_payment');
            $end_date = $subscription->get_date('end');
            
            // Format dates for display
            $start_date_display = $start_date ? date('F j, Y', strtotime($start_date)) : 'Unknown';
            $end_date_display = $end_date ? date('F j, Y', strtotime($end_date)) : ($next_payment ? date('F j, Y', strtotime($next_payment)) : 'N/A');
            
            // Get items for display (membership level) - use cache to avoid repeated calls
            if (!isset($subscription_items_cache[$subscription_id])) {
                $subscription_items_cache[$subscription_id] = $subscription->get_items();
            }
            $items = $subscription_items_cache[$subscription_id];
            $item_names = [];
            foreach ($items as $item) {
                $item_names[] = $item->get_name();
            }
            $membership_level = implode(', ', $item_names);

            // Map status to CSS class
            $status_class = 'status-' . $status;
            
            // Format status for display
            $status_display = ucwords(str_replace('-', ' ', $status));

            $output .= '<div class="lgl-membership-card ' . $status_class . '">';
            
            // Membership Level (instead of subscription ID)
            if (!empty($membership_level)) {
                $output .= '<h4>' . esc_html($membership_level) . '</h4>';
            }
            
            $output .= '<table class="lgl-membership-details">';
            
            // Status
            // $output .= '<tr><td>Status:</td>';
            // $output .= '<td><span class="lgl-status-badge ' . $status . '">' . esc_html($status_display) . '</span></td></tr>';
            
            // Member Since (Start Date)
            $output .= '<tr><td>Member Start Date:</td>';
            $output .= '<td>' . esc_html($start_date_display) . '</td></tr>';
            
            // Membership End Date / Renewal Date
            if ($status === 'pending-cancel' && $end_date) {
                $output .= '<tr><td>Membership Expires:</td>';
                $output .= '<td><strong>' . esc_html($end_date_display) . '</strong></td></tr>';
            } elseif ($next_payment) {
                $output .= '<tr><td>Renewal Date:</td>';
                $output .= '<td><strong>' . esc_html($end_date_display) . '</strong></td></tr>';
            } else {
                $output .= '<tr><td>Membership Expires:</td>';
                $output .= '<td><strong>' . esc_html($end_date_display) . '</strong></td></tr>';
            }
            
            // Manual Renewal Required - show upgrade message
            if ($requires_manual_renewal) {
                $output .= '<tr><td>Renewal Type:</td>';
                $output .= '<td><strong>Manual Renewal Required</strong></td></tr>';
            }
            
            $output .= '</table>';

            // Call to action for manual renewal - ONLY show for legacy subscriptions
            // Conditions:
            // 1. Must require manual renewal
            // 2. Must be a legacy subscription (has legacy products)
            // 3. Must be active, on-hold, or pending-cancel (pending-cancel are legacy subscriptions being cancelled)
            // 4. User must NOT have any active new (non-legacy) subscriptions
            $is_legacy_subscription = static::hasLegacyProducts($subscription);
            $is_active_legacy = in_array($status, ['active', 'on-hold', 'pending-cancel']) && $is_legacy_subscription;
            
            // Debug logging for ALL subscriptions to understand why notice is or isn't showing
            Helper::getInstance()->debug('🔍 Checking upgrade notice conditions', [
                'subscription_id' => $subscription_id,
                'status' => $status,
                'membership_level' => $membership_level,
                'requires_manual_renewal' => $requires_manual_renewal,
                'is_legacy_subscription' => $is_legacy_subscription,
                'is_active_legacy' => $is_active_legacy,
                'has_active_new_subscription' => $has_active_new_subscription,
                'condition_1_requires_manual' => $requires_manual_renewal,
                'condition_2_is_active_legacy' => $is_active_legacy,
                'condition_3_no_new_subscription' => !$has_active_new_subscription,
                'will_show_notice' => ($requires_manual_renewal && $is_active_legacy && !$has_active_new_subscription)
            ]);
            
            if ($requires_manual_renewal && $is_active_legacy && !$has_active_new_subscription) {
                Helper::getInstance()->debug('✅ Showing upgrade notice for legacy subscription', [
                    'subscription_id' => $subscription_id,
                    'status' => $status,
                    'membership_level' => $membership_level
                ]);
                $membership_url = home_url('/membership');
                $output .= '<div class="lgl-mt-15" style="padding: 15px; background: #fff3cd; border-left: 4px solid #ffc107; border-radius: 4px; margin-top: 15px;">';
                $output .= '<strong>🔄 Upgrade to Our New Membership System</strong><br>';
                $output .= '<p style="margin: 10px 0 0 0; font-size: 0.95em;">Your current membership requires manual renewal. ';
                $output .= 'Switch to our new membership products for a better experience.</p>';
                $output .= '<p class="lgl-mt-15" style="margin-top: 15px;"><a href="' . esc_url($membership_url) . '" class="lgl-btn" style="background: #007bff; color: white; padding: 10px 20px; text-decoration: none; border-radius: 4px; display: inline-block;">View New Membership Options →</a></p>';
                $output .= '</div>';
            }
            
            $output .= '</div>';
        }

        $output .= '</div>';

        return $output;
    }
    
    /**
     * Admin-only shortcode for showing global subscription renewal statistics
     * 
     * @return string HTML output
     */
    public static function adminSubscriptionStatsShortcode(): string {
        if (!current_user_can('manage_options')) {
            return '<div style="padding: 15px; background: #f8d7da; border: 1px solid #dc3545; border-radius: 4px;">
                    ❌ <strong>Access Denied:</strong> Admin only</div>';
        }

        // Get all subscriptions
        // PERFORMANCE FIX: Limit to 1000 subscriptions for admin stats to prevent memory issues on large sites
        $all_statuses = ['active', 'on-hold', 'pending', 'pending-cancel', 'cancelled', 'expired'];
        $subscriptions = wcs_get_subscriptions([
            'subscription_status' => $all_statuses,
            'subscriptions_per_page' => 1000 // Limited to prevent memory exhaustion
        ]);

        if (empty($subscriptions)) {
            return '<div style="padding: 15px; background: #f8d7da; border: 1px solid #dc3545; border-radius: 4px;">
                    ❌ <strong>No subscriptions found</strong></div>';
        }
        
        // Note if there might be more subscriptions
        $total_count = count($subscriptions);
        $has_more_note = $total_count >= 1000 ? '<p style="color: #856404; font-size: 0.9em; margin-top: 10px;"><em>Note: Displaying first 1000 subscriptions. Total may be higher.</em></p>' : '';

        // Calculate statistics
        $stats = [];
        $total_stats = [
            'total' => 0,
            'manual' => 0,
            'auto' => 0
        ];

        foreach ($subscriptions as $subscription) {
            $status = $subscription->get_status();
            $requires_manual = $subscription->get_requires_manual_renewal();
            
            if (!isset($stats[$status])) {
                $stats[$status] = [
                    'total' => 0,
                    'manual' => 0,
                    'auto' => 0
                ];
            }
            
            $stats[$status]['total']++;
            $total_stats['total']++;
            
            if ($requires_manual) {
                $stats[$status]['manual']++;
                $total_stats['manual']++;
            } else {
                $stats[$status]['auto']++;
                $total_stats['auto']++;
            }
        }

        // Build output
        $output = '<div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif; font-size: 14px;">';
        $output .= '<h3 style="margin: 0 0 20px 0;">📊 Global Subscription Renewal Statistics</h3>';
        $output .= $has_more_note;
        
        // Summary stats
        $auto_pct = $total_stats['total'] > 0 ? round(($total_stats['auto'] / $total_stats['total']) * 100, 1) : 0;
        $manual_pct = $total_stats['total'] > 0 ? round(($total_stats['manual'] / $total_stats['total']) * 100, 1) : 0;
        
        $output .= '<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 30px;">';
        
        $output .= '<div style="padding: 20px; background: #f8f9fa; border-left: 4px solid #007bff; border-radius: 4px;">';
        $output .= '<div style="font-size: 12px; color: #666; margin-bottom: 5px;">TOTAL SUBSCRIPTIONS</div>';
        $output .= '<div style="font-size: 32px; font-weight: 600;">' . $total_stats['total'] . '</div>';
        $output .= '</div>';
        
        $output .= '<div style="padding: 20px; background: #d4edda; border-left: 4px solid #28a745; border-radius: 4px;">';
        $output .= '<div style="font-size: 12px; color: #666; margin-bottom: 5px;">MANUAL RENEWAL</div>';
        $output .= '<div style="font-size: 32px; font-weight: 600; color: #28a745;">' . $total_stats['manual'] . '</div>';
        $output .= '<div style="font-size: 12px; color: #666;">' . $manual_pct . '%</div>';
        $output .= '</div>';
        
        $bg_color = $auto_pct > 50 ? '#f8d7da' : ($auto_pct > 10 ? '#fff3cd' : '#d4edda');
        $border_color = $auto_pct > 50 ? '#dc3545' : ($auto_pct > 10 ? '#ffc107' : '#28a745');
        $text_color = $auto_pct > 50 ? '#dc3545' : ($auto_pct > 10 ? '#ff6b08' : '#28a745');
        
        $output .= '<div style="padding: 20px; background: ' . $bg_color . '; border-left: 4px solid ' . $border_color . '; border-radius: 4px;">';
        $output .= '<div style="font-size: 12px; color: #666; margin-bottom: 5px;">AUTO-RENEW ENABLED</div>';
        $output .= '<div style="font-size: 32px; font-weight: 600; color: ' . $text_color . ';">' . $total_stats['auto'] . '</div>';
        $output .= '<div style="font-size: 12px; color: #666;">' . $auto_pct . '%</div>';
        $output .= '</div>';
        
        $output .= '</div>';

        // Detailed breakdown by status
        $output .= '<h4 style="margin: 30px 0 15px 0;">Breakdown by Status:</h4>';
        $output .= '<table style="width: 100%; border-collapse: collapse; box-shadow: 0 1px 3px rgba(0,0,0,0.1);">';
        $output .= '<thead><tr style="background: #f8f9fa;">';
        $output .= '<th style="padding: 12px; text-align: left; border-bottom: 2px solid #dee2e6; font-weight: 600;">Status</th>';
        $output .= '<th style="padding: 12px; text-align: center; border-bottom: 2px solid #dee2e6; font-weight: 600;">Total</th>';
        $output .= '<th style="padding: 12px; text-align: center; border-bottom: 2px solid #dee2e6; font-weight: 600;">Manual</th>';
        $output .= '<th style="padding: 12px; text-align: center; border-bottom: 2px solid #dee2e6; font-weight: 600;">Auto-Renew</th>';
        $output .= '<th style="padding: 12px; text-align: center; border-bottom: 2px solid #dee2e6; font-weight: 600;">Auto %</th>';
        $output .= '</tr></thead><tbody>';

        // Sort by total count descending
        uasort($stats, function($a, $b) {
            return $b['total'] - $a['total'];
        });

        foreach ($stats as $status => $counts) {
            $status_auto_pct = $counts['total'] > 0 ? round(($counts['auto'] / $counts['total']) * 100, 1) : 0;
            $pct_color = $status_auto_pct > 50 ? '#dc3545' : ($status_auto_pct > 10 ? '#ffc107' : '#28a745');
            
            $output .= '<tr style="border-bottom: 1px solid #dee2e6;">';
            $output .= '<td style="padding: 12px; font-weight: 600; text-transform: uppercase; font-size: 12px;">' . esc_html($status) . '</td>';
            $output .= '<td style="padding: 12px; text-align: center;">' . $counts['total'] . '</td>';
            $output .= '<td style="padding: 12px; text-align: center; color: #28a745; font-weight: 600;">' . $counts['manual'] . '</td>';
            $output .= '<td style="padding: 12px; text-align: center; color: #dc3545; font-weight: 600;">' . $counts['auto'] . '</td>';
            $output .= '<td style="padding: 12px; text-align: center; color: ' . $pct_color . '; font-weight: 600;">' . $status_auto_pct . '%</td>';
            $output .= '</tr>';
        }

        // Totals row
        $output .= '<tr style="background: #f8f9fa; font-weight: 600;">';
        $output .= '<td style="padding: 12px; border-top: 2px solid #dee2e6;">TOTAL</td>';
        $output .= '<td style="padding: 12px; text-align: center; border-top: 2px solid #dee2e6;">' . $total_stats['total'] . '</td>';
        $output .= '<td style="padding: 12px; text-align: center; color: #28a745; border-top: 2px solid #dee2e6;">' . $total_stats['manual'] . '</td>';
        $output .= '<td style="padding: 12px; text-align: center; color: #dc3545; border-top: 2px solid #dee2e6;">' . $total_stats['auto'] . '</td>';
        $output .= '<td style="padding: 12px; text-align: center; color: ' . $text_color . '; border-top: 2px solid #dee2e6;">' . $auto_pct . '%</td>';
        $output .= '</tr>';

        $output .= '</tbody></table>';

        // Warning if auto-renew is still high
        if ($auto_pct > 10) {
            $output .= '<div style="margin-top: 30px; padding: 20px; background: #fff3cd; border-left: 4px solid #ffc107; border-radius: 4px;">';
            $output .= '<h4 style="margin: 0 0 10px 0;">⚠️ Warning</h4>';
            $output .= '<p style="margin: 0;">' . $total_stats['auto'] . ' subscriptions (' . $auto_pct . '%) still have auto-renewal enabled. ';
            $output .= 'Consider running the comprehensive update to set all subscriptions to manual renewal.</p>';
            $output .= '</div>';
        } else {
            $output .= '<div style="margin-top: 30px; padding: 20px; background: #d4edda; border-left: 4px solid #28a745; border-radius: 4px;">';
            $output .= '<h4 style="margin: 0 0 10px 0;">✓ Looking Good!</h4>';
            $output .= '<p style="margin: 0;">Only ' . $auto_pct . '% of subscriptions have auto-renewal enabled. The prevention hooks should keep this low.</p>';
            $output .= '</div>';
        }

        $output .= '<p style="margin-top: 20px; font-size: 12px; color: #666;"><em>Last updated: ' . current_time('F j, Y g:i a') . '</em></p>';
        $output .= '</div>';

        return $output;
    }
    
    /**
     * Handle AJAX batch processing
     * 
     * @return void
     */
    public static function handleBatchAjax(): void {
        check_ajax_referer('lgl_subscription_batch', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Access denied']);
        }
        
        $batch_number = isset($_POST['batch_number']) && $_POST['batch_number'] !== '' ? intval($_POST['batch_number']) : null;
        $report = static::runComprehensiveSubscriptionRenewalUpdate($batch_number);
        
        wp_send_json_success($report);
    }
    
    /**
     * Admin-only shortcode for running the comprehensive update (batched)
     * Processes subscriptions in batches to prevent gateway timeouts
     * 
     * @return string HTML output
     */
    public static function adminUpdateAllSubscriptionsShortcode(): string {
        if (!current_user_can('manage_options')) {
            return '<div style="padding: 15px; background: #f8d7da; border: 1px solid #dc3545; border-radius: 4px;">
                    ❌ <strong>Access Denied:</strong> Admin only</div>';
        }

        // Safety check - require confirmation parameter
        if (!isset($_GET['confirm']) || $_GET['confirm'] !== 'yes') {
            // Get current admin page URL or use subscription management page
            $current_page = isset($_GET['page']) ? sanitize_text_field($_GET['page']) : 'lgl-subscription-management';
            $confirm_url = add_query_arg(
                ['page' => $current_page, 'confirm' => 'yes'],
                admin_url('admin.php')
            );
            
            return '<div style="padding: 20px; background: #fff3cd; border: 1px solid #ffc107; border-radius: 4px;">
                    <h3 style="margin: 0 0 15px 0;">⚠️ Comprehensive Subscription Update</h3>
                    <p>This will update ALL subscriptions (across all statuses) to require manual renewal.</p>
                    <p><strong>Additionally, subscriptions with legacy products will be:</strong></p>
                    <ul>
                        <li>Set to "Pending Cancellation" status</li>
                        <li>Manual renewal will still be enforced (as safeguard)</li>
                        <li>Renewal orders will be prevented automatically</li>
                    </ul>
                    <p><strong>This action will affect:</strong></p>
                    <ul>
                        <li>Active subscriptions</li>
                        <li>On-hold subscriptions</li>
                        <li>Cancelled subscriptions</li>
                        <li>Pending subscriptions</li>
                        <li>All other subscription statuses</li>
                    </ul>
                    <p><strong>📦 Processing:</strong> Subscriptions will be processed in batches of ' . self::BATCH_SIZE . ' to prevent timeouts.</p>
                    <p><a href="' . esc_url($confirm_url) . '" style="display: inline-block; padding: 12px 24px; background: #dc3545; color: white; text-decoration: none; border-radius: 4px; font-weight: 600;">⚠️ Confirm and Run Update</a></p>
                    </div>';
        }

        // Start batched processing - show progress UI
        $ajax_url = admin_url('admin-ajax.php');
        $nonce = wp_create_nonce('lgl_subscription_batch');
        
        return '<div id="lgl-batch-progress" style="padding: 20px;">
                    <div id="lgl-progress-bar-container" style="background: #f0f0f0; border-radius: 4px; height: 30px; margin: 20px 0; position: relative; overflow: hidden;">
                        <div id="lgl-progress-bar" style="background: #0073aa; height: 100%; width: 0%; transition: width 0.3s; display: flex; align-items: center; justify-content: center; color: white; font-weight: 600; font-size: 12px;">0%</div>
                    </div>
                    <div id="lgl-progress-status" style="margin: 15px 0; font-size: 14px; color: #666;">Initializing...</div>
                    <div id="lgl-progress-details" style="margin: 15px 0; padding: 15px; background: #f8f9fa; border-radius: 4px; display: none;">
                        <table style="width: 100%; border-collapse: collapse;">
                            <tr><td style="padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;">Updated:</td><td id="lgl-count-updated" style="padding: 8px; border-bottom: 1px solid #ddd;">0</td></tr>
                            <tr><td style="padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;">Already Manual:</td><td id="lgl-count-already" style="padding: 8px; border-bottom: 1px solid #ddd;">0</td></tr>
                            <tr><td style="padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;">Cancelled (Legacy):</td><td id="lgl-count-cancelled" style="padding: 8px; border-bottom: 1px solid #ddd;">0</td></tr>
                            <tr><td style="padding: 8px; font-weight: 600;">Failed:</td><td id="lgl-count-failed" style="padding: 8px;">0</td></tr>
                        </table>
                    </div>
                    <div id="lgl-complete-message" style="display: none; padding: 20px; background: #d4edda; border: 1px solid #28a745; border-radius: 4px; margin-top: 20px;">
                        <h3 style="margin: 0 0 15px 0;">✓ Subscription Update Complete</h3>
                        <div id="lgl-final-results"></div>
                    </div>
                </div>
                <script>
                (function($) {
                    var batchNumber = null;
                    var isProcessing = false;
                    
                    function processBatch() {
                        if (isProcessing) return;
                        isProcessing = true;
                        
                        $.ajax({
                            url: "' . esc_js($ajax_url) . '",
                            type: "POST",
                            data: {
                                action: "lgl_process_subscription_batch",
                                nonce: "' . esc_js($nonce) . '",
                                batch_number: batchNumber
                            },
                            success: function(response) {
                                isProcessing = false;
                                
                                // WordPress AJAX returns {success: true, data: {...}}
                                var data = response.success ? response.data : response;
                                
                                if (data.error) {
                                    $("#lgl-progress-status").html("<span style=\"color: #dc3545;\">❌ Error: " + data.error + "</span>");
                                    return;
                                }
                                
                                // Update progress
                                var processed = data.processed || 0;
                                var total = data.total || 1;
                                var percent = Math.round((processed / total) * 100);
                                
                                $("#lgl-progress-bar").css("width", percent + "%").text(percent + "%");
                                
                                // Update counts
                                $("#lgl-count-updated").text(data.updated || 0);
                                $("#lgl-count-already").text(data.already_manual || 0);
                                $("#lgl-count-cancelled").text(data.cancelled_legacy || 0);
                                $("#lgl-count-failed").text(data.failed || 0);
                                $("#lgl-progress-details").show();
                                
                                if (data.batch_complete) {
                                    // All batches complete
                                    $("#lgl-progress-status").html("<span style=\"color: #28a745; font-weight: 600;\">✓ Complete! Processed " + processed + " subscriptions.</span>");
                                    $("#lgl-complete-message").show();
                                    
                                    var finalHtml = "<table style=\"width: 100%; border-collapse: collapse; margin: 20px 0;\">";
                                    finalHtml += "<tr><td style=\"padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;\">Total:</td><td style=\"padding: 8px; border-bottom: 1px solid #ddd;\">" + total + "</td></tr>";
                                    finalHtml += "<tr><td style=\"padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;\">Updated:</td><td style=\"padding: 8px; border-bottom: 1px solid #ddd; color: #28a745;\">" + (data.updated || 0) + "</td></tr>";
                                    finalHtml += "<tr><td style=\"padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;\">Already Manual:</td><td style=\"padding: 8px; border-bottom: 1px solid #ddd;\">" + (data.already_manual || 0) + "</td></tr>";
                                    finalHtml += "<tr><td style=\"padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;\">Cancelled (Legacy):</td><td style=\"padding: 8px; border-bottom: 1px solid #ddd; color: #ffc107;\">" + (data.cancelled_legacy || 0) + "</td></tr>";
                                    finalHtml += "<tr><td style=\"padding: 8px; font-weight: 600;\">Failed:</td><td style=\"padding: 8px; color: " + ((data.failed || 0) > 0 ? "#dc3545" : "#28a745") + ";\">" + (data.failed || 0) + "</td></tr>";
                                    finalHtml += "</table>";
                                    $("#lgl-final-results").html(finalHtml);
                                } else {
                                    // Continue with next batch
                                    batchNumber = data.batch_number;
                                    $("#lgl-progress-status").html("Processing batch " + (data.batch_number || 0) + " of " + (data.total_batches || 0) + " (" + processed + " / " + total + " subscriptions)");
                                    
                                    // Process next batch after short delay
                                    setTimeout(processBatch, 500);
                                }
                            },
                            error: function(xhr, status, error) {
                                isProcessing = false;
                                $("#lgl-progress-status").html("<span style=\"color: #dc3545;\">❌ Error processing batch: " + error + "</span>");
                            }
                        });
                    }
                    
                    // Start processing
                    processBatch();
                })(jQuery);
                </script>';

        $output = '<div style="padding: 20px; background: #d4edda; border: 1px solid #28a745; border-radius: 4px;">';
        $output .= '<h3 style="margin: 0 0 15px 0;">✓ Subscription Update Complete</h3>';
        $output .= '<table style="width: 100%; border-collapse: collapse; margin: 20px 0;">';
        $output .= '<tr><td style="padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;">Total Subscriptions:</td><td style="padding: 8px; border-bottom: 1px solid #ddd;">' . $report['total'] . '</td></tr>';
        $output .= '<tr><td style="padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;">Successfully Updated:</td><td style="padding: 8px; border-bottom: 1px solid #ddd; color: #28a745; font-weight: 600;">' . $report['updated'] . '</td></tr>';
        $output .= '<tr><td style="padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;">Already Manual:</td><td style="padding: 8px; border-bottom: 1px solid #ddd;">' . $report['already_manual'] . '</td></tr>';
        $output .= '<tr><td style="padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;">Cancelled (Legacy Products):</td><td style="padding: 8px; border-bottom: 1px solid #ddd; color: #ffc107; font-weight: 600;">' . ($report['cancelled_legacy'] ?? 0) . '</td></tr>';
        $output .= '<tr><td style="padding: 8px; font-weight: 600; border-bottom: 1px solid #ddd;">Failed:</td><td style="padding: 8px; border-bottom: 1px solid #ddd; color: ' . ($report['failed'] > 0 ? '#dc3545' : '#28a745') . '; font-weight: 600;">' . $report['failed'] . '</td></tr>';
        $output .= '</table>';
        
        if (!empty($report['cancelled_ids'])) {
            $output .= '<div style="margin-top: 20px; padding: 15px; background: #fff3cd; border-left: 4px solid #ffc107; border-radius: 4px;">';
            $output .= '<h4 style="margin: 0 0 10px 0;">⚠️ Legacy Subscriptions Cancelled</h4>';
            $output .= '<p style="margin: 0 0 10px 0;">' . count($report['cancelled_ids']) . ' subscription(s) with legacy products have been set to "Pending Cancellation" to prevent renewal at old pricing.</p>';
            $output .= '<p style="margin: 0; font-size: 0.9em; color: #666;">These subscriptions still have manual renewal enabled as a safeguard, but renewal orders will be prevented.</p>';
            $output .= '</div>';
        }

        if (!empty($report['by_status'])) {
            $output .= '<h4 style="margin: 20px 0 10px 0;">Breakdown by Status:</h4>';
            $output .= '<table style="width: 100%; border-collapse: collapse;">';
            $output .= '<tr style="background: #f8f9fa;"><th style="padding: 8px; text-align: left; border: 1px solid #ddd;">Status</th><th style="padding: 8px; text-align: center; border: 1px solid #ddd;">Total</th><th style="padding: 8px; text-align: center; border: 1px solid #ddd;">Updated</th><th style="padding: 8px; text-align: center; border: 1px solid #ddd;">Already Manual</th><th style="padding: 8px; text-align: center; border: 1px solid #ddd;">Cancelled Legacy</th><th style="padding: 8px; text-align: center; border: 1px solid #ddd;">Failed</th></tr>';
            foreach ($report['by_status'] as $status => $stats) {
                $output .= '<tr>';
                $output .= '<td style="padding: 8px; border: 1px solid #ddd; font-weight: 600;">' . esc_html($status) . '</td>';
                $output .= '<td style="padding: 8px; text-align: center; border: 1px solid #ddd;">' . $stats['total'] . '</td>';
                $output .= '<td style="padding: 8px; text-align: center; border: 1px solid #ddd; color: #28a745; font-weight: 600;">' . $stats['updated'] . '</td>';
                $output .= '<td style="padding: 8px; text-align: center; border: 1px solid #ddd;">' . $stats['already_manual'] . '</td>';
                $output .= '<td style="padding: 8px; text-align: center; border: 1px solid #ddd; color: #ffc107; font-weight: 600;">' . ($stats['cancelled_legacy'] ?? 0) . '</td>';
                $output .= '<td style="padding: 8px; text-align: center; border: 1px solid #ddd;">' . $stats['failed'] . '</td>';
                $output .= '</tr>';
            }
            $output .= '</table>';
        }

        $output .= '<p style="margin: 20px 0 0 0;"><em>📋 Check error logs for detailed information about each subscription.</em></p>';
        $output .= '</div>';

        return $output;
    }
    
    /**
     * Shortcode handler for subscription renewal
     */
    public static function renewalShortcode(array $atts): string {
        // Reset the option to allow re-running if needed
        if (isset($atts['reset']) && $atts['reset'] === 'true') {
            update_option(static::UPDATE_OPTION_KEY, false);
        }
        
        Helper::getInstance()->debug('LGL Subscription Renewal: Shortcode executed');
        
        // Run comprehensive update instead of basic one
        $report = static::runComprehensiveSubscriptionRenewalUpdate();
        
        return sprintf(
            'Subscription renewal update completed. Updated %d, Already Manual: %d, Failed: %d out of %d total subscriptions.',
            $report['updated'],
            $report['already_manual'],
            $report['failed'],
            $report['total']
        );
    }
    
    /**
     * Shortcode handler for displaying manual renewal status
     */
    public static function displayManualRenewalShortcode(array $atts): string {
        return static::displayManualRenewalStatus($atts);
    }
    
    /**
     * Legacy shortcode support (deprecated)
     */
    public static function legacyRenewalShortcode(array $atts): string {
        // Log deprecation warning
        Helper::getInstance()->debug('LGL Subscription Renewal: Legacy shortcode "run_subscription_renewal" used. Please update to "lgl_run_subscription_renewal"');
        return static::renewalShortcode($atts);
    }
    
    /**
     * Legacy shortcode support (deprecated)
     */
    public static function legacyDisplayShortcode(array $atts): string {
        // Log deprecation warning  
        Helper::getInstance()->debug('LGL Subscription Renewal: Legacy shortcode "display_requires_manual_renewal" used. Please update to "lgl_display_manual_renewal_status"');
        return static::displayManualRenewalShortcode($atts);
    }
    
    /**
     * Reset the renewal update flag (for debugging)
     */
    public static function resetRenewalFlag(): void {
        delete_option(static::UPDATE_OPTION_KEY);
        Helper::getInstance()->debug('LGL Subscription Renewal: Update flag reset');
    }
    
    /**
     * Check if WooCommerce Subscriptions is available
     */
    public static function isWooCommerceSubscriptionsActive(): bool {
        return function_exists('wcs_get_subscriptions');
    }
}
