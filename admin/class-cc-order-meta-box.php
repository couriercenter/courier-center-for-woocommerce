<?php
/**
 * Order Meta Box - HPOS compatible with AJAX
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class CC_Order_Meta_Box {

    public function __construct() {
        // Register meta box - both legacy posts and HPOS specific hooks
        add_action( 'add_meta_boxes_shop_order', array( $this, 'add_meta_box_legacy' ) );
        add_action( 'add_meta_boxes_woocommerce_page_wc-orders', array( $this, 'add_meta_box_hpos' ) );

        // Αυτόματη δημιουργία voucher όταν η παραγγελία περάσει στο επιλεγμένο status
        add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_auto_create_voucher_on_status_change' ), 20, 4 );

        // AJAX handlers
        add_action( 'wp_ajax_cc_create_voucher', array( $this, 'ajax_create_voucher' ) );
        add_action( 'wp_ajax_cc_void_shipment', array( $this, 'ajax_void_shipment' ) );
        add_action( 'wp_ajax_cc_update_status', array( $this, 'ajax_update_status' ) );
        add_action( 'wp_ajax_cc_remove_boxnow', array( $this, 'ajax_remove_boxnow' ) );
        add_action( 'wp_ajax_cc_set_boxnow_locker', array( $this, 'ajax_set_boxnow_locker' ) );

        // PDF download handler
        add_action( 'admin_post_cc_download_voucher', array( $this, 'download_voucher_pdf' ) );

        // Tracking column — legacy orders UI
        add_filter( 'manage_shop_order_posts_columns', array( $this, 'add_tracking_column' ) );
        add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_tracking_column' ), 10, 2 );

        // Tracking column — HPOS orders UI
        add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_tracking_column' ) );
        add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_tracking_column_hpos' ), 10, 2 );

        // Enqueue admin JS only on order edit pages
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
    }

    /**
     * Add meta box for legacy posts UI
     */
    public function add_meta_box_legacy() {
        add_meta_box(
            'cc-order-actions',
            '🚚 Courier Center',
            array( $this, 'render_meta_box' ),
            'shop_order',
            'side',
            'high'
        );
    }

    /**
     * Add meta box for HPOS orders UI
     */
    public function add_meta_box_hpos() {
        add_meta_box(
            'cc-order-actions',
            '🚚 Courier Center',
            array( $this, 'render_meta_box' ),
            wc_get_page_screen_id( 'shop-order' ),
            'side',
            'high'
        );
    }

    /**
     * Enqueue inline JS on order edit screens
     */
    public function enqueue_scripts( $hook ) {
        $is_order_screen = false;

        if ( $hook === 'post.php' || $hook === 'post-new.php' ) {
            global $post;
            if ( $post && $post->post_type === 'shop_order' ) {
                $is_order_screen = true;
            }
        }

        if ( $hook === 'woocommerce_page_wc-orders' ) {
            $is_order_screen = true;
        }

        if ( ! $is_order_screen ) {
            return;
        }

        wp_register_script( 'cc-order-actions', '', array( 'jquery' ), '0.2.0', true );
        wp_enqueue_script( 'cc-order-actions' );

        $inline_js = "
        jQuery(document).ready(function(\$) {

            // Toggle multi-parcel
            \$('#cc-multi-parcel').on('change', function() {
                if (\$(this).is(':checked')) {
                    \$('#cc-parcel-count-wrap').show();
                } else {
                    \$('#cc-parcel-count-wrap').hide();
                    \$('#cc-parcel-count').val(2);
                }
            });

            // Create voucher (override = παράκαμψη ελέγχου μεθόδου αποστολής)
            function ccDoCreateVoucher(override) {
                var \$form = \$('#cc-create-voucher-form');
                var \$button = \$('#cc-create-voucher-btn');
                var \$status = \$('#cc-ajax-status');
                var originalText = \$button.data('origText');
                if ( ! originalText ) { originalText = \$button.text(); \$button.data('origText', originalText); }

                // BOX NOW «Επιλογή από χάρτη» (Mode B): στέλνεται το locker που διάλεξε ο merchant
                var bnPick = \$form.find('[name=boxnow]').is(':checked') && \$form.find('[name=cc_bn_mode]:checked').val() === 'pick';
                \$status.html('').removeClass('cc-error cc-success');
                if ( bnPick && ! \$form.find('[name=locker_id]').val() ) {
                    \$status.addClass('cc-error').html(ccOrderAjax.bnCountry === 'CY' ? '❌ Επιλέξτε locker από τον χάρτη.' : '❌ Επιλέξτε locker από τον χάρτη ή «Αυτόματη εύρεση».');
                    return;
                }

                \$button.prop('disabled', true).text('⏳ Δημιουργία...');

                \$.ajax({
                    url: ccOrderAjax.ajaxUrl,
                    type: 'POST',
                    data: {
                        action: 'cc_create_voucher',
                        nonce: ccOrderAjax.nonce,
                        order_id: \$form.find('[name=order_id]').val(),
                        service_type: \$form.find('[name=service_type]').val(),
                        boxnow: \$form.find('[name=boxnow]').is(':checked') ? '1' : '0',
                        locker_id: bnPick ? \$form.find('[name=locker_id]').val() : '',
                        locker_name: bnPick ? \$form.find('[name=locker_name]').val() : '',
                        locker_country: ccOrderAjax.bnCountry,
                        at_station: \$form.find('[name=at_station]').is(':checked') ? '1' : '0',
                        return_option: \$form.find('[name=return_option]:checked').val() || 'none',
                        parcel_count: \$('#cc-multi-parcel').is(':checked') ? parseInt(\$('#cc-parcel-count').val()) : 1,
                        pickup_point: \$form.find('[name=pickup_point]').val() || '',
                        override: override ? '1' : '0'
                    },
                    success: function(response) {
                        if (response.success) {
                            \$status.addClass('cc-success').html('✅ ' + response.data.message);
                            setTimeout(function() { location.reload(); }, 1000);
                        } else {
                            \$button.prop('disabled', false).text(originalText);
                            if (response.data && response.data.needs_override) {
                                \$status.addClass('cc-error').html('⚠️ ' + (response.data.message || ''));
                                if ( confirm('Είστε σίγουροι ότι θέλετε να δημιουργήσετε την αποστολή στην Courier Center;') ) {
                                    ccDoCreateVoucher(true);
                                }
                                return;
                            }
                            \$status.addClass('cc-error').html('❌ ' + (response.data.message || 'Σφάλμα'));
                        }
                    },
                    error: function(xhr, status, error) {
                        \$button.prop('disabled', false).text(originalText);
                        \$status.addClass('cc-error').html('❌ AJAX error: ' + error);
                    }
                });
            }

            // Create voucher handler
            \$(document).on('click', '#cc-create-voucher-btn', function(e) {
                e.preventDefault();
                ccDoCreateVoucher(false);
            });

            // Void shipment handler
            \$(document).on('click', '#cc-void-btn', function(e) {
                e.preventDefault();

                if ( ! confirm('⚠️ Είστε σίγουροι ότι θέλετε να ακυρώσετε αυτή την αποστολή;') ) {
                    return;
                }

                var \$button = \$('#cc-void-btn');
                var \$status = \$('#cc-ajax-status');
                var originalText = \$button.text();
                var orderId = new URLSearchParams(window.location.search).get('id') || new URLSearchParams(window.location.search).get('post');

                \$button.prop('disabled', true).text('⏳ Ακύρωση...');
                \$status.html('').removeClass('cc-error cc-success');

                \$.ajax({
                    url: ccOrderAjax.ajaxUrl,
                    type: 'POST',
                    data: {
                        action: 'cc_void_shipment',
                        nonce: ccOrderAjax.nonce,
                        order_id: orderId
                    },
                    success: function(response) {
                        if (response.success) {
                            \$status.addClass('cc-success').html('✅ ' + response.data.message);
                            setTimeout(function() { location.reload(); }, 1000);
                        } else {
                            \$button.prop('disabled', false).text(originalText);
                            \$status.addClass('cc-error').html('❌ ' + (response.data.message || 'Σφάλμα'));
                        }
                    },
                    error: function(xhr, status, error) {
                        \$button.prop('disabled', false).text(originalText);
                        \$status.addClass('cc-error').html('❌ AJAX error: ' + error);
                    }
                });
            });

            // Update status handler
            \$(document).on('click', '#cc-status-btn', function(e) {
                e.preventDefault();

                var \$button = \$('#cc-status-btn');
                var \$status = \$('#cc-ajax-status');
                var originalText = \$button.text();
                var orderId = new URLSearchParams(window.location.search).get('id') || new URLSearchParams(window.location.search).get('post');

                \$button.prop('disabled', true).text('⏳ Ενημέρωση...');
                \$status.html('').removeClass('cc-error cc-success');

                \$.ajax({
                    url: ccOrderAjax.ajaxUrl,
                    type: 'POST',
                    data: {
                        action: 'cc_update_status',
                        nonce: ccOrderAjax.nonce,
                        order_id: orderId
                    },
                    success: function(response) {
                        if (response.success) {
                            \$status.addClass('cc-success').html('✅ ' + response.data.message);
                            setTimeout(function() { location.reload(); }, 1500);
                        } else {
                            \$button.prop('disabled', false).text(originalText);
                            \$status.addClass('cc-error').html('❌ ' + (response.data.message || 'Σφάλμα'));
                        }
                    },
                    error: function(xhr, status, error) {
                        \$button.prop('disabled', false).text(originalText);
                        \$status.addClass('cc-error').html('❌ AJAX error: ' + error);
                    }
                });
            });

            // Remove BOX NOW handler
            \$(document).on('click', '#cc-remove-boxnow-btn', function(e) {
                e.preventDefault();

                if ( ! confirm('⚠️ Είστε σίγουροι ότι θέλετε να αφαιρέσετε την επιλογή BOX NOW;\\n\\nΗ παραγγελία θα δημιουργηθεί ως κανονική αποστολή Courier Center.') ) {
                    return;
                }

                var \$button  = \$(this);
                var \$status  = \$('#cc-ajax-status');
                var orderId  = \$button.data('order-id');
                var nonce    = \$button.data('nonce');

                \$button.prop('disabled', true).text('⏳ Αφαίρεση...');
                \$status.html('').removeClass('cc-error cc-success');

                \$.ajax({
                    url: ccOrderAjax.ajaxUrl,
                    type: 'POST',
                    data: {
                        action: 'cc_remove_boxnow',
                        nonce: nonce,
                        order_id: orderId
                    },
                    success: function(response) {
                        if (response.success) {
                            \$status.addClass('cc-success').html('✅ ' + response.data.message);
                            setTimeout(function() { location.reload(); }, 1000);
                        } else {
                            \$button.prop('disabled', false).text('↩️ Αφαίρεση επιλογής BOX NOW');
                            \$status.addClass('cc-error').html('❌ ' + (response.data.message || 'Σφάλμα'));
                        }
                    },
                    error: function(xhr, status, error) {
                        \$button.prop('disabled', false).text('↩️ Αφαίρεση επιλογής BOX NOW');
                        \$status.addClass('cc-error').html('❌ AJAX error: ' + error);
                    }
                });
            });

            // ── Χάρτης BOX NOW (ο πελάτης λέει στο τηλέφωνο ποιο locker θέλει) ──
            // Ίδιο SDK με το checkout: φρέσκο #boxnowmap + ξαναφόρτωμα του script σε κάθε άνοιγμα.
            var bnHandlers = null;
            window._bn_map_widget_config = {
                partnerId: ccOrderAjax.bnPartnerId,
                parentElement: '#boxnowmap',
                afterSelect: function(selected) {
                    var h = bnHandlers;
                    bnHandlers = null;
                    \$('#cc-bn-admin-overlay').removeClass('cc-open');
                    if (h) {
                        // το SDK δίνει τη διεύθυνση HTML-encoded (π.χ. &amp;)
                        h.select({ id: String(selected.boxnowLockerId || ''), name: \$('<textarea>').html(selected.boxnowLockerAddressLine1 || '').val() });
                    }
                }
            };

            function ccBnOpen(handlers) {
                bnHandlers = handlers;
                \$('#boxnowmap').replaceWith('<div id=\"boxnowmap\"></div>');
                \$('script[src*=\"widget-cdn.boxnow.\"]').remove();
                \$('#cc-bn-admin-overlay').addClass('cc-open');
                var s = document.createElement('script');
                s.src = 'https://widget-cdn.boxnow.' + (ccOrderAjax.bnCountry === 'CY' ? 'cy' : 'gr') + '/map-widget/client/v5.js';
                s.onload = function() {
                    var btn = document.querySelector('#cc-bn-admin-overlay .boxnow-map-widget-button');
                    if (btn) { btn.click(); }
                };
                s.onerror = function() {
                    ccBnClose();
                    \$('#cc-ajax-status').removeClass('cc-success').addClass('cc-error').html('❌ Ο χάρτης BOX NOW δεν φόρτωσε. Δοκιμάστε ξανά.');
                };
                document.head.appendChild(s);
            }

            function ccBnClose() {
                var h = bnHandlers;
                bnHandlers = null;
                \$('#cc-bn-admin-overlay').removeClass('cc-open');
                if (h && h.cancel) { h.cancel(); }
            }

            \$(document).on('click', '#cc-bn-admin-close', function(e) { e.preventDefault(); ccBnClose(); });
            \$(document).on('click', '#cc-bn-admin-overlay', function(e) { if (e.target === this) { ccBnClose(); } });

            // Mode B: BOX NOW → «Αυτόματη εύρεση» ή «Επιλογή από χάρτη»
            function ccBnPicked(locker) {
                var \$form = \$('#cc-create-voucher-form');
                \$form.find('[name=locker_id]').val(locker ? locker.id : '');
                \$form.find('[name=locker_name]').val(locker ? locker.name : '');
                \$('#cc-bn-picked-name').text(locker ? (locker.name || locker.id) : '');
                \$('#cc-bn-picked').toggle(!! locker);
            }

            function ccBnPickFromMap() {
                ccBnOpen({
                    select: function(locker) { ccBnPicked(locker); },
                    cancel: function() {
                        if ( ! \$('#cc-create-voucher-form [name=locker_id]').val() ) {
                            \$('#cc-create-voucher-form [name=cc_bn_mode][value=pick]').prop('checked', false);
                            \$('#cc-create-voucher-form [name=cc_bn_mode][value=auto]').prop('checked', true);
                        }
                    }
                });
            }

            \$(document).on('change', '#cc-create-voucher-form input[type=checkbox][name=boxnow]', function() {
                \$('#cc-bn-mode-wrap').toggle(\$(this).is(':checked'));
                if (\$(this).is(':checked')) { \$('#cc-create-voucher-form [name=at_station]').prop('checked', false); }
            });
            // Παραλαβή από κατάστημα ή BOX NOW: ένα από τα δύο
            \$(document).on('change', '#cc-create-voucher-form [name=at_station]', function() {
                if (\$(this).is(':checked')) {
                    \$('#cc-create-voucher-form input[type=checkbox][name=boxnow]').prop('checked', false);
                    \$('#cc-bn-mode-wrap').hide();
                }
            });
            \$(document).on('change', '#cc-create-voucher-form [name=cc_bn_mode]', function() {
                if (\$(this).val() === 'pick') {
                    if ( ! \$('#cc-create-voucher-form [name=locker_id]').val() ) { ccBnPickFromMap(); }
                } else {
                    ccBnPicked(null);
                }
            });
            \$(document).on('click', '#cc-bn-change', function(e) { e.preventDefault(); ccBnPickFromMap(); });

            // Mode A / AUTO: νέο locker → αποθήκευση στην παραγγελία
            \$(document).on('click', '#cc-change-locker-btn', function(e) {
                e.preventDefault();
                var \$button = \$(this);
                var \$status = \$('#cc-ajax-status');
                ccBnOpen({ select: function(locker) {
                    \$button.prop('disabled', true);
                    \$status.html('').removeClass('cc-error cc-success');
                    \$.post(ccOrderAjax.ajaxUrl, {
                        action: 'cc_set_boxnow_locker',
                        nonce: ccOrderAjax.nonce,
                        order_id: \$button.data('order-id'),
                        locker_id: locker.id,
                        locker_name: locker.name,
                        locker_country: ccOrderAjax.bnCountry
                    }).done(function(response) {
                        if (response.success) {
                            \$status.addClass('cc-success').html('✅ ' + response.data.message);
                            setTimeout(function() { location.reload(); }, 1000);
                        } else {
                            \$button.prop('disabled', false);
                            \$status.addClass('cc-error').html('❌ ' + ((response.data && response.data.message) || 'Σφάλμα'));
                        }
                    }).fail(function(xhr, status, error) {
                        \$button.prop('disabled', false);
                        \$status.addClass('cc-error').html('❌ AJAX error: ' + error);
                    });
                } });
            });

        });
        ";

        wp_add_inline_script( 'cc-order-actions', $inline_js );

        wp_localize_script( 'cc-order-actions', 'ccOrderAjax', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'cc_create_voucher_nonce' ),
            'bnPartnerId' => 10853,
            'bnCountry'   => $this->screen_boxnow_country(),
        ) );
    }

    /** Η χώρα του χάρτη BOX NOW για την παραγγελία της οθόνης (CY μόνο για παράδοση Κύπρου). */
    private function screen_boxnow_country() {
        $order_id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : ( isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0 );
        $order    = $order_id ? wc_get_order( $order_id ) : false;
        return ( $order instanceof WC_Order && 'CY' === CC_Shipment_Builder::destination_country( $order ) ) ? 'CY' : 'GR';
    }

    /**
     * Render meta box content
     */
    public function render_meta_box( $post_or_order ) {
        $order = $post_or_order instanceof WP_Post
            ? wc_get_order( $post_or_order->ID )
            : $post_or_order;

        if ( ! $order ) {
            echo '<p>Δεν βρέθηκε η παραγγελία.</p>';
            return;
        }

        $voucher_number  = $order->get_meta( '_cc_voucher_number' );
        $tracking_number = $order->get_meta( '_cc_tracking_number' );
        $is_voided       = $order->get_meta( '_cc_voided' ) === '1';
        $cc_status       = $order->get_meta( '_cc_shipment_status' );
        $cc_status_desc  = $order->get_meta( '_cc_shipment_status_desc' );
        $cc_status_date  = $order->get_meta( '_cc_status_updated_at' );

        ?>
        <div class="cc-order-meta-box">
            <style>
                .cc-order-meta-box { padding: 10px 0; }
                .cc-voucher-info {
                    background: #e7f5e9;
                    border-left: 4px solid #46b450;
                    padding: 12px;
                    margin: 10px 0;
                    border-radius: 3px;
                }
                .cc-voucher-info strong { display: block; margin-bottom: 8px; color: #2c3338; }
                .cc-voucher-info p { margin: 5px 0; font-size: 13px; }
                .cc-status-box {
                    background: #f0f6fc;
                    border-left: 4px solid #2271b1;
                    padding: 10px 12px;
                    margin: 10px 0;
                    border-radius: 3px;
                    font-size: 12px;
                }
                .cc-status-box.cc-status-delivered {
                    background: #e7f5e9;
                    border-left-color: #46b450;
                }
                .cc-status-box.cc-status-failed {
                    background: #fff3cd;
                    border-left-color: #dba617;
                }
                .cc-status-box.cc-status-returned {
                    background: #fce8e6;
                    border-left-color: #dc3232;
                }
                .cc-button-group { margin-top: 10px; }
                .cc-button-group .button,
                .cc-button-group a.button { width: 100%; margin-bottom: 8px; text-align: center; display: block; box-sizing: border-box; }
                .cc-service-select { width: 100%; margin-bottom: 10px; }
                .cc-checkbox-label {
                    display: block;
                    margin: 10px 0;
                    padding: 8px;
                    background: #f6f7f7;
                    border-radius: 3px;
                }
                                .cc-return-options {
                    margin: 10px 0;
                    padding: 10px;
                    background: #f6f7f7;
                    border-radius: 3px;
                }
                .cc-radio-label {
                    display: block;
                    padding: 6px 4px;
                    margin: 3px 0;
                    border-radius: 3px;
                    cursor: pointer;
                    font-size: 13px;
                    line-height: 1.4;
                }
                .cc-radio-label:hover {
                    background: #edf1f5;
                }
                .cc-radio-label input[type="radio"] {
                    margin-right: 6px;
                }
                .cc-radio-label small {
                    color: #666;
                    margin-left: 22px;
                }
                #cc-ajax-status {
                    margin-top: 10px;
                    padding: 8px;
                    border-radius: 3px;
                    font-size: 12px;
                }
                #cc-ajax-status.cc-success {
                    background: #e7f5e9;
                    border-left: 3px solid #46b450;
                    color: #1e6823;
                }
                #cc-ajax-status.cc-error {
                    background: #fce8e6;
                    border-left: 3px solid #dc3232;
                    color: #8b0000;
                }
            </style>

            <?php if ( $voucher_number && $is_voided ) : ?>
                <!-- VOIDED STATE: ιστορικό του ακυρωμένου AWB.
                     Δεν σταματά τη ροή — από κάτω ακολουθεί η κανονική φόρμα δημιουργίας,
                     ώστε να μπορεί να ξαναγίνει αποστολή η ίδια παραγγελία. -->
                <div class="cc-voucher-info" style="background: #fce8e6; border-left-color: #dc3232;">
                    <strong>❌ Αποστολή Ακυρωμένη</strong>
                    <p><strong>AWB:</strong> <del><?php echo esc_html( $voucher_number ); ?></del></p>
                </div>
            <?php endif; ?>

            <?php if ( $voucher_number && ! $is_voided ) : ?>
                <?php
                $return_awb    = $order->get_meta( '_cc_return_awb' );
                $return_option = $order->get_meta( '_cc_return_option' );

                $return_labels_display = array(
                    'optional'  => 'Προαιρετικό',
                    'mandatory' => 'Υποχρεωτικό',
                );
                ?>
                <div class="cc-voucher-info">
                    <strong>✅ Voucher Δημιουργήθηκε</strong>
                    <p><strong>AWB:</strong> <?php echo esc_html( $voucher_number ); ?></p>
                    <?php $this->render_pickup_point_info( $order ); ?>
                    <?php if ( $tracking_number && $tracking_number !== $voucher_number ) : ?>
                        <p><strong>Tracking:</strong> <?php echo esc_html( $tracking_number ); ?></p>
                    <?php endif; ?>
                    <?php $boxnow_outbound = $order->get_meta( '_cc_boxnow_outbound' ); ?>
                    <?php if ( ! empty( $boxnow_outbound ) ) : ?>
                        <p><strong>📦 BOX NOW Parcel ID:</strong> <?php echo esc_html( $boxnow_outbound ); ?></p>
                    <?php endif; ?>

                    <?php
                    // Εμφάνιση locker info αν η παραγγελία είχε locker από checkout
                    $display_locker_id   = $order->get_meta( '_boxnow_locker_id' );
                    $display_locker_name = $order->get_meta( '_boxnow_locker_name' );
                    if ( ! empty( $display_locker_id ) ) :
                    ?>
                        <div style="margin-top:8px; padding:8px 10px; background:#f0faf2; border:1px solid #7bc47f; border-radius:3px;">
                            <strong style="color:#2c6e35;">📦 BOX NOW Locker</strong><br>
                            <span style="font-size:12px;"><?php echo esc_html( $display_locker_name ?: $display_locker_id ); ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if ( CC_Station_Checkout::order_wants( $order ) && $order->get_meta( '_cc_boxnow' ) !== '1' ) : ?>
                        <p><strong>🏪 Παραλαβή από κατάστημα Courier Center</strong></p>
                    <?php endif; ?>

                    <?php if ( ! empty( $return_awb ) ) : ?>
                        <div style="margin-top: 10px; padding-top: 10px; border-top: 1px dashed #b8d4b8;">
                            <strong style="display: block; color: #1e6823;">↩️ Επιστροφικό (<?php echo esc_html( $return_labels_display[ $return_option ] ?? '' ); ?>)</strong>
                            <p><strong>Return AWB:</strong> <?php echo esc_html( $return_awb ); ?></p>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ( $cc_status_desc ) :
                    // Determine status color class
                    $status_class = '';
                    $final_statuses = array( '29', '87' ); // delivered
                    $failed_statuses = array( '28', '30' ); // failed delivery
                    $returned_statuses = array( '25', '99', '14' ); // returned/cancelled

                    if ( in_array( $cc_status, $final_statuses, true ) ) {
                        $status_class = 'cc-status-delivered';
                    } elseif ( in_array( $cc_status, $failed_statuses, true ) ) {
                        $status_class = 'cc-status-failed';
                    } elseif ( in_array( $cc_status, $returned_statuses, true ) ) {
                        $status_class = 'cc-status-returned';
                    }
                ?>
                    <div class="cc-status-box <?php echo esc_attr( $status_class ); ?>">
                        <strong>📍 <?php echo esc_html( $cc_status_desc ); ?></strong>
                        <?php if ( $cc_status_date ) : ?>
                            <br><small>Τελ. ενημέρωση: <?php echo esc_html( $cc_status_date ); ?></small>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php
                $print_url = wp_nonce_url(
                    admin_url( 'admin-post.php?action=cc_download_voucher&order_id=' . $order->get_id() ),
                    'cc_download_voucher_' . $order->get_id()
                );
                ?>
                <div class="cc-button-group">
                    <a href="<?php echo esc_url( $print_url ); ?>" target="_blank" class="button button-primary">
                        📄 Εκτύπωση Ετικέτας
                    </a>
                    <button type="button" id="cc-status-btn" class="button button-secondary">🔄 Ενημέρωση Status</button>
                    <button type="button" id="cc-void-btn" class="button button-secondary" style="color: #b32d2e;">❌ Ακύρωση Αποστολής</button>
                </div>

                <div id="cc-ajax-status"></div>

            <?php else : ?>
                <?php
                // ── Ανίχνευση Mode A / AUTO (παραγγελία με BOX NOW από checkout) ──────
                $boxnow_locker_id     = $order->get_meta( '_boxnow_locker_id' );
                $boxnow_locker_name   = $order->get_meta( '_boxnow_locker_name' );
                $boxnow_delivery_mode = $order->get_meta( '_boxnow_delivery_mode' );
                if ( '' === (string) $boxnow_delivery_mode && empty( $boxnow_locker_id ) && CC_BoxNow_Checkout::is_forced_for_order( $order ) ) {
                    $boxnow_delivery_mode = 'auto'; // κλειδωμένο BOX NOW στο checkout, η επιλογή δεν έφτασε (1.6.3)
                }
                $has_checkout_locker  = ! empty( $boxnow_locker_id );
                $has_auto_locker      = ( $boxnow_delivery_mode === 'auto' && empty( $boxnow_locker_id ) );
                $delivery_country     = CC_Shipment_Builder::destination_country( $order );
                ?>

                <?php if ( $has_checkout_locker ) : ?>
                <!-- ═══════════════════════════════════════════════════════════
                     MODE A: Παραγγελία ΜΕ συγκεκριμένο locker (pick mode)
                     ═══════════════════════════════════════════════════════════ -->

                <div style="background:#f0faf2; border:1px solid #7bc47f; border-radius:4px; padding:10px 12px; margin-bottom:12px;">
                    <strong>📦 BOX NOW Locker (επιλεγμένο)</strong><br>
                    <span style="font-size:13px; color:#2c6e35; display:block; margin-top:4px;">
                        <?php echo esc_html( $boxnow_locker_name ?: $boxnow_locker_id ); ?>
                    </span>
                    <small style="color:#888;">ID: <?php echo esc_html( $boxnow_locker_id ); ?></small>
                </div>

                <button type="button" id="cc-change-locker-btn" class="button button-secondary"
                        style="width:100%; margin-bottom:12px;"
                        data-order-id="<?php echo esc_attr( $order->get_id() ); ?>">
                    🗺️ Αλλαγή locker
                </button>

                <div id="cc-create-voucher-form">
                    <input type="hidden" name="order_id"     value="<?php echo esc_attr( $order->get_id() ); ?>">
                    <input type="hidden" name="service_type" value="next_day">
                    <input type="hidden" name="boxnow"       value="1">
                    <input type="hidden" name="return_option" value="none">
                    <input type="hidden" name="parcel_count"  value="1">
                    <?php $this->render_pickup_point_select( $order ); ?>
                    <button type="button" id="cc-create-voucher-btn" class="button button-primary" style="width:100%; height:36px;">
                        🚀 Δημιουργία BOX NOW Voucher
                    </button>
                </div>

                <button type="button" id="cc-remove-boxnow-btn" class="button button-secondary"
                        style="width:100%; margin-top:8px; color:#8b4513;"
                        data-order-id="<?php echo esc_attr( $order->get_id() ); ?>"
                        data-nonce="<?php echo esc_attr( wp_create_nonce( 'cc_remove_boxnow_' . $order->get_id() ) ); ?>">
                    ↩️ Αφαίρεση επιλογής BOX NOW
                </button>

                <div id="cc-ajax-status"></div>

                <?php elseif ( $has_auto_locker ) : ?>
                <!-- ═══════════════════════════════════════════════════════════
                     MODE AUTO: Παραγγελία με αυτόματη εύρεση locker
                     ═══════════════════════════════════════════════════════════ -->

                <div style="background:#fff8e1; border:1px solid #ffc107; border-radius:4px; padding:10px 12px; margin-bottom:12px;">
                    <?php if ( 'CY' === $delivery_country ) : ?>
                    <strong>📦 BOX NOW Κύπρου — λείπει το locker</strong><br>
                    <span style="font-size:12px; color:#7a6000; display:block; margin-top:4px;">
                        Διαλέξτε locker από τον χάρτη πριν δημιουργήσετε το voucher.
                    </span>
                    <?php else : ?>
                    <strong>📦 BOX NOW — Αυτόματη εύρεση Locker</strong><br>
                    <span style="font-size:12px; color:#7a6000; display:block; margin-top:4px;">
                        Ο πελάτης επέλεξε αυτόματη παράδοση στο κοντινότερο διαθέσιμο BOX NOW Locker.
                    </span>
                    <?php endif; ?>
                </div>

                <button type="button" id="cc-change-locker-btn" class="button button-secondary"
                        style="width:100%; margin-bottom:12px;"
                        data-order-id="<?php echo esc_attr( $order->get_id() ); ?>">
                    🗺️ Επιλογή locker από χάρτη
                </button>

                <div id="cc-create-voucher-form">
                    <input type="hidden" name="order_id"      value="<?php echo esc_attr( $order->get_id() ); ?>">
                    <input type="hidden" name="service_type"  value="next_day">
                    <input type="hidden" name="boxnow"        value="1">
                    <input type="hidden" name="return_option" value="none">
                    <input type="hidden" name="parcel_count"  value="1">
                    <?php $this->render_pickup_point_select( $order ); ?>
                    <button type="button" id="cc-create-voucher-btn" class="button button-primary" style="width:100%; height:36px;">
                        🚀 Δημιουργία BOX NOW Voucher
                    </button>
                </div>

                <button type="button" id="cc-remove-boxnow-btn" class="button button-secondary"
                        style="width:100%; margin-top:8px; color:#8b4513;"
                        data-order-id="<?php echo esc_attr( $order->get_id() ); ?>"
                        data-nonce="<?php echo esc_attr( wp_create_nonce( 'cc_remove_boxnow_' . $order->get_id() ) ); ?>">
                    ↩️ Αφαίρεση επιλογής BOX NOW
                </button>

                <div id="cc-ajax-status"></div>

                <?php else : ?>
                <!-- ═══════════════════════════════════════════════════════════
                     MODE B: Κανονική παραγγελία — όλες οι επιλογές
                     ═══════════════════════════════════════════════════════════ -->

                <p style="margin-bottom: 10px;">Δημιουργήστε voucher για αυτή την παραγγελία:</p>

                <?php
                // Προεπισκόπηση της διεύθυνσης όπως θα σταλεί στο API — ώστε τυχόν
                // πρόβλημα (π.χ. αριθμός οδού σε custom πεδίο) να φανεί πριν τη δημιουργία
                $preview_builder = new CC_Shipment_Builder( $order );
                ?>
                <p style="font-size:12px; color:#666; margin-bottom:10px;">
                    📮 Διεύθυνση voucher: <?php echo esc_html( $preview_builder->get_consignee_address_preview() ); ?>
                </p>

                <div id="cc-create-voucher-form">
                    <input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">

                    <label for="cc_service_type" style="display: block; margin-bottom: 5px; font-weight: 600;">
                        📦 Υπηρεσία:
                    </label>
                    <select name="service_type" id="cc_service_type" class="cc-service-select">
                        <option value="next_day">Επόμενη Μέρα</option>
                        <option value="same_day_3h">Αυθημερόν 3 ώρες</option>
                        <option value="same_day_5h">Αυθημερόν 5 ώρες</option>
                    </select>

                    <div class="cc-field-group" style="border:1px solid #ddd; border-radius:4px; padding:10px; margin:8px 0; background:#f9f9f9;">
                        <label style="font-weight:600; display:block; margin-bottom:6px;">
                            📦 Πολλαπλή Αποστολή:
                        </label>
                        <label style="display:flex; align-items:center; gap:6px;">
                            <input type="checkbox" id="cc-multi-parcel" value="1" />
                            <span style="font-size:12px;">Ενεργοποίηση πολλαπλών τεμαχίων</span>
                        </label>
                        <div id="cc-parcel-count-wrap" style="display:none; margin-top:8px;">
                            <label style="font-size:12px; display:flex; align-items:center; gap:6px;">
                                Αριθμός Τεμαχίων:
                                <input type="number" id="cc-parcel-count" value="2" min="2" max="99"
                                       style="width:60px;" />
                            </label>
                        </div>
                    </div>

                    <div class="cc-return-options">
                        <label style="display: block; margin-bottom: 5px; font-weight: 600;">
                            ↩️ Επιστροφικό:
                        </label>
                        <label class="cc-radio-label">
                            <input type="radio" name="return_option" value="none" checked>
                            <span>Χωρίς επιστροφικό</span>
                        </label>
                        <label class="cc-radio-label">
                            <input type="radio" name="return_option" value="optional">
                            <span><strong>Προαιρετικό</strong></span>
                            <br><small>Ο παραλήπτης μπορεί να το ενεργοποιήσει αργότερα</small>
                        </label>
                        <label class="cc-radio-label">
                            <input type="radio" name="return_option" value="mandatory">
                            <span><strong>Υποχρεωτικό</strong></span>
                            <br><small>Ο courier θα παραλάβει το επιστροφικό κατά την παράδοση</small>
                        </label>
                    </div>

                    <label class="cc-checkbox-label">
                        <input type="checkbox" name="boxnow" value="1">
                        <strong>📦 BOX NOW Locker</strong>
                        <br>
                        <small style="color: #666;"><?php echo 'CY' === $delivery_country ? 'Κύπρος: επιλογή από χάρτη και κυπριακό κινητό' : 'Αυτόματη αναζήτηση ή επιλογή από χάρτη'; ?></small>
                    </label>

                    <div id="cc-bn-mode-wrap" class="cc-return-options" style="display:none; margin-top:-6px;">
                        <?php if ( 'CY' !== $delivery_country ) : ?>
                        <label class="cc-radio-label">
                            <input type="radio" name="cc_bn_mode" value="auto" checked>
                            <span><strong>Αυτόματη εύρεση</strong></span>
                            <br><small>Κοντινότερο locker σε ακτίνα 1.5km</small>
                        </label>
                        <?php endif; ?>
                        <label class="cc-radio-label">
                            <input type="radio" name="cc_bn_mode" value="pick">
                            <span><strong>Επιλογή από χάρτη</strong></span>
                        </label>
                        <div id="cc-bn-picked" style="display:none; margin-top:6px; padding:8px 10px; background:#f0faf2; border:1px solid #7bc47f; border-radius:3px; font-size:12px;">
                            📦 <span id="cc-bn-picked-name" style="color:#2c6e35;"></span>
                            <a href="#" id="cc-bn-change" style="display:block; margin-top:4px;">Αλλαγή</a>
                        </div>
                        <input type="hidden" name="locker_id" value="">
                        <input type="hidden" name="locker_name" value="">
                    </div>

                    <?php if ( 'GR' === $delivery_country ) : ?>
                    <label class="cc-checkbox-label">
                        <input type="checkbox" name="at_station" value="1" <?php checked( CC_Station_Checkout::order_wants( $order ) ); ?>>
                        <strong>🏪 Παραλαβή από κατάστημα</strong>
                        <br>
                        <small style="color: #666;">Ο παραλήπτης το παίρνει από το κατάστημα Courier Center που εξυπηρετεί τον ΤΚ του</small>
                    </label>
                    <?php endif; ?>

                    <?php $this->render_pickup_point_select( $order ); ?>
                    <button type="button" id="cc-create-voucher-btn" class="button button-primary" style="width: 100%; height: 36px;">
                        🚀 Δημιουργία Voucher
                    </button>
                </div>

                <div id="cc-ajax-status"></div>

                <?php endif; // Mode A / AUTO / Mode B ?>

                <?php $this->render_boxnow_map_modal(); ?>

            <?php endif; // voucher exists or not ?>
        </div>
        <?php
    }

    /**
     * Dropdown «Σημείο αποστολής» στη φόρμα δημιουργίας — μόνο όταν υπάρχουν υποκωδικοί.
     * Προεπιλογή: το σημείο που είχε η παραγγελία (επαναδημιουργία μετά από ακύρωση),
     * αλλιώς το προεπιλεγμένο των ρυθμίσεων.
     */
    public function render_pickup_point_select( $order ) {
        if ( ! CC_Pickup_Points::has_sub_points() ) {
            return;
        }

        $selected = (string) $order->get_meta( '_cc_pickup_point' );
        if ( '' === $selected || ! CC_Pickup_Points::get_point( $selected ) ) {
            $selected = CC_Pickup_Points::get_default_code();
        }
        ?>
        <label for="cc_pickup_point" style="display: block; margin: 8px 0 5px; font-weight: 600;">
            📍 Σημείο αποστολής:
        </label>
        <select name="pickup_point" id="cc_pickup_point" class="cc-service-select">
            <?php foreach ( CC_Pickup_Points::get_points() as $point ) : ?>
                <option value="<?php echo esc_attr( $point['code'] ); ?>" <?php selected( $selected, $point['code'] ); ?>>
                    <?php echo esc_html( CC_Pickup_Points::display_label( $point ) ); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    /**
     * Modal με τον χάρτη BOX NOW (ίδιο SDK με το checkout) — ο merchant διαλέγει
     * το locker που του είπε ο πελάτης στο τηλέφωνο.
     */
    public function render_boxnow_map_modal() {
        ?>
        <style>
            #cc-bn-admin-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.55); z-index: 100000; align-items: center; justify-content: center; padding: 20px; box-sizing: border-box; }
            #cc-bn-admin-overlay.cc-open { display: flex; }
            #cc-bn-admin-modal { background: #fff; border-radius: 8px; width: 100%; max-width: 900px; max-height: 90vh; overflow: hidden; display: flex; flex-direction: column; box-shadow: 0 24px 64px rgba(0,0,0,0.22); }
            #cc-bn-admin-header { display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-bottom: 1px solid #efefef; }
            #cc-bn-admin-header img { height: 28px; width: auto; border-radius: 5px; }
            #cc-bn-admin-header span { flex: 1; font-size: 14px; font-weight: 600; }
            #cc-bn-admin-overlay #boxnowmap { width: 100%; min-height: 520px; flex: 1; overflow: hidden; }
            #cc-bn-admin-overlay #boxnowmap iframe { width: 100%; height: 100%; min-height: 520px; border: none; display: block; }
        </style>
        <div id="cc-bn-admin-overlay">
            <div id="cc-bn-admin-modal" role="dialog" aria-modal="true">
                <div id="cc-bn-admin-header">
                    <img src="<?php echo esc_url( CC_WC_PLUGIN_URL . 'assets/img/boxnow-logo.png' ); ?>" alt="BOX NOW">
                    <span>Επιλογή Locker</span>
                    <button type="button" id="cc-bn-admin-close" class="button">✕</button>
                </div>
                <a href="javascript:;" class="boxnow-map-widget-button" aria-hidden="true" tabindex="-1"></a>
                <div id="boxnowmap"></div>
            </div>
        </div>
        <?php
    }

    /** Το locker που έστειλε ο χάρτης του admin, ή null. */
    private function posted_locker() {
        $id = isset( $_POST['locker_id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST['locker_id'] ) ) ) : '';
        if ( '' === $id ) {
            return null;
        }
        // Το SDK του χάρτη δίνει τη διεύθυνση HTML-encoded (π.χ. «&amp;»)
        $name = isset( $_POST['locker_name'] )
            ? sanitize_text_field( html_entity_decode( wp_unslash( $_POST['locker_name'] ), ENT_QUOTES, 'UTF-8' ) )
            : '';
        $country = isset( $_POST['locker_country'] ) && 'CY' === $_POST['locker_country'] ? 'CY' : 'GR';
        return array( 'id' => substr( $id, 0, 64 ), 'name' => $name, 'country' => $country );
    }

    /** Γράφει το locker στην παραγγελία όπως το checkout (pick mode)· το save() το κάνει ο caller. */
    private function apply_locker( $order, array $locker ) {
        $order->update_meta_data( '_boxnow_delivery_mode', 'pick' );
        $order->update_meta_data( '_boxnow_locker_id', $locker['id'] );
        $order->update_meta_data( '_boxnow_locker_code', $locker['id'] );
        $order->update_meta_data( '_boxnow_locker_name', $locker['name'] );
        $order->update_meta_data( '_boxnow_locker_country', $locker['country'] );
    }

    /**
     * Από ποιο σημείο βγήκε το voucher (και πού χρεώνεται, αν διαφέρει).
     * Ο κωδικός φαίνεται ακόμα κι αν το σημείο έχει σβηστεί από τις ρυθμίσεις.
     */
    public function render_pickup_point_info( $order ) {
        $code = (string) $order->get_meta( '_cc_pickup_point' );
        if ( '' === $code || ! CC_Pickup_Points::has_sub_points() ) {
            return;
        }

        $point     = CC_Pickup_Points::get_point( $code );
        $requestor = (string) $order->get_meta( '_cc_requestor_account' );
        ?>
        <p><strong>📍 Σημείο:</strong> <?php echo esc_html( $point ? CC_Pickup_Points::display_label( $point ) : $code ); ?></p>
        <?php if ( '' !== $requestor && $requestor !== $code ) : ?>
            <p><strong>Χρέωση:</strong> <?php echo esc_html( $requestor ); ?></p>
        <?php endif; ?>
        <?php
    }

    /**
     * AJAX handler for voucher creation - REAL API CALL
     */
    public function ajax_create_voucher() {
        if ( ! check_ajax_referer( 'cc_create_voucher_nonce', 'nonce', false ) ) {
            wp_send_json_error( array( 'message' => 'Invalid nonce' ) );
        }

        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( array( 'message' => 'Unauthorized' ) );
        }

        $order_id = isset( $_POST['order_id'] ) ? intval( $_POST['order_id'] ) : 0;

        if ( ! $order_id ) {
            wp_send_json_error( array( 'message' => 'Missing order ID' ) );
        }

        $order = wc_get_order( $order_id );

        if ( ! $order ) {
            wp_send_json_error( array( 'message' => 'Order not found' ) );
        }

        // Κλείδωμα ώστε ταυτόχρονες αιτήσεις να μη φτιάξουν δεύτερο AWB —
        // ξεκλειδώνει αυτόματα στο τέλος του request
        if ( ! CC_Shipment_Builder::acquire_voucher_lock( $order_id ) ) {
            wp_send_json_error( array( 'message' => '⏳ Δημιουργείται ήδη voucher για αυτή την παραγγελία (από άλλον χρήστη ή αυτόματα). Ανανέωσε τη σελίδα σε λίγα δευτερόλεπτα.' ) );
        }

        // Φρέσκα meta από τη βάση — μπορεί να τα έγραψε η αίτηση που κρατούσε το κλείδωμα
        $order->read_meta_data( true );

        // Allow re-creation after void
        $existing_voucher = $order->get_meta( '_cc_voucher_number' );
        $is_voided        = $order->get_meta( '_cc_voided' ) === '1';

        if ( $existing_voucher && ! $is_voided ) {
            wp_send_json_error( array( 'message' => 'Υπάρχει ήδη ενεργό voucher για αυτή την παραγγελία' ) );
        }

        // Μέθοδος αποστολής που δεν διαχειρίζεται το plugin → ζήτα επιβεβαίωση (override)
        $override = isset( $_POST['override'] ) && $_POST['override'] === '1';
        if ( ! $override && ! CC_Shipment_Builder::is_handled_order( $order ) ) {
            wp_send_json_error( array(
                'needs_override' => true,
                'message'        => sprintf(
                    'Η παραγγελία χρησιμοποιεί μέθοδο αποστολής «%s», που δεν διαχειρίζεται το plugin.',
                    $order->get_shipping_method() ?: '—'
                ),
            ) );
        }

        $service_type = isset( $_POST['service_type'] ) ? sanitize_text_field( $_POST['service_type'] ) : 'next_day';

        // BOX NOW «Επιλογή από χάρτη» στη φόρμα: το locker μπαίνει στην παραγγελία πριν το payload
        // (αποθηκεύεται μαζί με το voucher· σε σφάλμα δεν γράφεται τίποτα)
        $picked_locker = ( isset( $_POST['boxnow'] ) && $_POST['boxnow'] === '1' ) ? $this->posted_locker() : null;
        if ( $picked_locker ) {
            $this->apply_locker( $order, $picked_locker );
        }

        CC_BoxNow_Checkout::apply_forced( $order ); // κλειδωμένο BOX NOW χωρίς επιλογή → αυτόματη εύρεση (1.6.3)
        $boxnow       = ( isset( $_POST['boxnow'] ) && $_POST['boxnow'] === '1' )
                        || ! empty( $order->get_meta( '_boxnow_locker_id' ) )
                        || $order->get_meta( '_boxnow_delivery_mode' ) === 'auto';
        $parcel_count = isset( $_POST['parcel_count'] ) ? intval( $_POST['parcel_count'] ) : 1;
        $parcel_count = max( 1, min( 99, $parcel_count ) );
        $at_station   = isset( $_POST['at_station'] ) && $_POST['at_station'] === '1';

        // Validate return option
        $return_option = isset( $_POST['return_option'] ) ? sanitize_text_field( $_POST['return_option'] ) : 'none';
        if ( ! in_array( $return_option, array( 'none', 'optional', 'mandatory' ), true ) ) {
            $return_option = 'none';
        }

        $builder = new CC_Shipment_Builder( $order, array(), $parcel_count );

        // Σημείο αποστολής: κενό = το προεπιλεγμένο των ρυθμίσεων
        $pickup_point = isset( $_POST['pickup_point'] ) ? sanitize_text_field( wp_unslash( $_POST['pickup_point'] ) ) : '';
        if ( '' === $pickup_point ) {
            $pickup_point = CC_Pickup_Points::get_default_code();
        }
        $point_check = $builder->use_pickup_point( $pickup_point );
        if ( is_wp_error( $point_check ) ) {
            wp_send_json_error( array( 'message' => $point_check->get_error_message() ) );
        }

        $settings_check = $builder->validate_settings();
        if ( is_wp_error( $settings_check ) ) {
            wp_send_json_error( array( 'message' => $settings_check->get_error_message() ) );
        }

        $order_check = $builder->validate_order();
        if ( is_wp_error( $order_check ) ) {
            wp_send_json_error( array( 'message' => $order_check->get_error_message() ) );
        }

        $options_check = $builder->validate_options( $service_type, $boxnow, $at_station );
        if ( is_wp_error( $options_check ) ) {
            wp_send_json_error( array( 'message' => $options_check->get_error_message() ) );
        }

        // BOX NOW δεν δέχεται αντικαταβολή
        if ( $boxnow && $order->get_payment_method() === 'cod' ) {
            wp_send_json_error( array(
                'message' => '❌ Το BOX NOW δεν υποστηρίζει αντικαταβολή. Αλλάξτε τον τρόπο πληρωμής ή απενεργοποιήστε το BOX NOW Locker.',
            ) );
        }

        // Build the payload
        $payload = $builder->build_payload( $service_type, $boxnow, $return_option, $at_station );

        $api    = new CC_API();
        $result = $api->create_shipment( $payload );

        if ( is_wp_error( $result ) ) {
            $order->add_order_note( '❌ Σφάλμα δημιουργίας voucher: ' . $result->get_error_message() );
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }

        $voucher_number  = $result['ShipmentNumber'] ?? '';
        $tracking_number = isset( $result['TrackingNumbers'][0] ) ? $result['TrackingNumbers'][0] : $voucher_number;

        if ( empty( $voucher_number ) ) {
            $api_message = $result['Errors'][0]['Message']
                ?? $result['ErrorMessage']
                ?? $result['Message']
                ?? 'Το API δεν επέστρεψε ShipmentNumber';
            wp_send_json_error( array( 'message' => $api_message ) );
        }

        // Clear old voided data if re-creating
        if ( $is_voided ) {
            $order->delete_meta_data( '_cc_voided' );
            $order->delete_meta_data( '_cc_voided_at' );
            $order->delete_meta_data( '_cc_shipment_status' );
            $order->delete_meta_data( '_cc_shipment_status_desc' );
            $order->delete_meta_data( '_cc_shipment_action_code' );
            $order->delete_meta_data( '_cc_status_updated_at' );

            // Τα παρακάτω γράφονται μόνο υπό συνθήκη παρακάτω, οπότε χωρίς καθάρισμα
            // θα επιβίωναν από το ακυρωμένο voucher και θα εμφανίζονταν ως δεδομένα του νέου.
            $order->delete_meta_data( '_cc_return_awb' );
            $order->delete_meta_data( '_cc_boxnow_fallback' );
            $order->delete_meta_data( '_cc_boxnow_assigned_locker' );
            $order->delete_meta_data( '_cc_boxnow_outbound' );
        }

        // Save meta
        $builder->save_pickup_point_meta();
        $order->update_meta_data( '_cc_voucher_number', $voucher_number );
        $order->update_meta_data( '_cc_tracking_number', $tracking_number );
        $order->update_meta_data( '_cc_service_type', $service_type );
        $order->update_meta_data( '_cc_boxnow', $boxnow ? '1' : '0' );
        $order->update_meta_data( CC_Station_Checkout::META, $at_station ? '1' : '0' );
        $order->update_meta_data( '_cc_return_option', $return_option );
        $order->update_meta_data( '_cc_created_at', current_time( 'mysql' ) );
        $order->delete_meta_data( '_cc_picked_up_at' ); // νέο voucher: η παραλαβή μετράει ξανά

        // BOX NOW Parcel ID — το API το επιστρέφει μόνο σε αποστολές BOX NOW,
        // οπότε η ύπαρξη της τιμής είναι από μόνη της η ένδειξη ότι υπάρχει δέμα BOX NOW.
        if ( ! empty( $result['OutboundShipmentNumber'] ) ) {
            $order->update_meta_data( '_cc_boxnow_outbound', sanitize_text_field( $result['OutboundShipmentNumber'] ) );
        }

        // Save return AWB if exists
        $return_awb = '';
        if ( $return_option !== 'none' ) {
            // Το API μπορεί να επιστρέψει το return AWB σε διάφορα πεδία
            // Δοκιμάζουμε τα πιο πιθανά
            if ( ! empty( $result['ReturnShipmentNumber'] ) ) {
                $return_awb = $result['ReturnShipmentNumber'];
            } elseif ( ! empty( $result['ReturnAWB'] ) ) {
                $return_awb = $result['ReturnAWB'];
            } elseif ( ! empty( $result['ReturnTrackingNumbers'][0] ) ) {
                $return_awb = $result['ReturnTrackingNumbers'][0];
            } elseif ( isset( $result['TrackingNumbers'][1] ) ) {
                // Κάποιες υλοποιήσεις επιστρέφουν το return AWB ως δεύτερο στοιχείο
                $return_awb = $result['TrackingNumbers'][1];
            }

            if ( ! empty( $return_awb ) ) {
                $order->update_meta_data( '_cc_return_awb', $return_awb );
            }
        }

        $boxnow_fallback      = false;
        $assigned_locker_code = '';

        if ( $boxnow ) {
            $contractor_note = $result['ContractorResultNote'] ?? '';

            if ( stripos( $contractor_note, 'No locker found' ) !== false ) {
                $boxnow_fallback = true;
                $order->update_meta_data( '_cc_boxnow_fallback', '1' );
            } else {
                $assigned_locker_code = $result['AssignedLockerCode']
                    ?? $result['LockerCode']
                    ?? $result['DestinationLockerCode']
                    ?? $result['LockerDeliveryInfo']['Code']
                    ?? '';

                if ( empty( $assigned_locker_code ) && ! empty( $contractor_note ) ) {
                    if ( preg_match( '/locker[:\s#]*(\w+)/i', $contractor_note, $m ) ) {
                        $assigned_locker_code = $m[1];
                    }
                }

                if ( ! empty( $assigned_locker_code ) ) {
                    $order->update_meta_data( '_cc_boxnow_assigned_locker', $assigned_locker_code );
                }
            }
        }

        $order->save();

        // Order note
        $service_labels = array(
            'next_day'    => 'Επόμενη Μέρα',
            'same_day_3h' => 'Αυθημερόν 3h',
            'same_day_5h' => 'Αυθημερόν 5h',
        );
        $service_label = $service_labels[ $service_type ] ?? 'Επόμενη Μέρα';
        $boxnow_label  = ( $boxnow ? ' + BOX NOW' : '' ) . ( $at_station ? ' + Παραλαβή από κατάστημα' : '' );

        $return_labels = array(
            'none'      => '',
            'optional'  => ' + Προαιρετικό Επιστροφικό',
            'mandatory' => ' + Υποχρεωτικό Επιστροφικό',
        );
        $return_label = $return_labels[ $return_option ] ?? '';

        $note = sprintf(
            '✅ Courier Center voucher: %s | Υπηρεσία: %s%s%s%s',
            $voucher_number,
            $service_label,
            $boxnow_label,
            $return_label,
            $builder->pickup_point_note()
        );

        if ( ! empty( $return_awb ) ) {
            $note .= ' | Return AWB: ' . $return_awb;
        }

        if ( $boxnow ) {
            if ( $boxnow_fallback ) {
                $note .= ' | ⚠️ Δεν βρέθηκε locker - αποστέλλεται door-to-door';
            } elseif ( ! empty( $assigned_locker_code ) ) {
                $requested_code = $this->get_requested_locker_code( $order );
                if ( ! empty( $requested_code ) && $requested_code !== $assigned_locker_code ) {
                    $note .= ' | 📦 Locker: ' . $assigned_locker_code . ' (ζητήθηκε: ' . $requested_code . ')';
                } else {
                    $note .= ' | 📦 Locker: ' . $assigned_locker_code;
                }
            } else {
                $delivery_mode = $order->get_meta( '_boxnow_delivery_mode' );
                if ( $delivery_mode === 'auto' ) {
                    $note .= ' | 📦 Κοντινότερο διαθέσιμο Locker';
                }
            }
        }

        $order->add_order_note( $note );

        wp_send_json_success( array(
            'message'         => 'Voucher δημιουργήθηκε: ' . $voucher_number,
            'voucher_number'  => $voucher_number,
            'tracking_number' => $tracking_number,
        ) );
    }

    /**
     * Αυτόματη δημιουργία voucher (Επόμενη Μέρα) όταν μια παραγγελία περάσει
     * στην κατάσταση που έχει επιλέξει ο χρήστης στις Ρυθμίσεις
     * ("🤖 Αυτόματη Δημιουργία Voucher" → Ενεργοποίηση + Κατάσταση).
     *
     * Hooked στο woocommerce_order_status_changed( $order_id, $old_status, $new_status, $order ).
     */
    public function maybe_auto_create_voucher_on_status_change( $order_id, $old_status, $new_status, $order ) {
        if ( get_option( 'cc_wc_auto_create_enabled', '0' ) !== '1' ) {
            return;
        }

        $trigger_status = get_option( 'cc_wc_auto_create_status', '' );
        if ( empty( $trigger_status ) || $new_status !== $trigger_status ) {
            return;
        }

        // Κλείδωμα ώστε π.χ. διπλό webhook πληρωμής να μη φτιάξει δεύτερο AWB
        if ( ! CC_Shipment_Builder::acquire_voucher_lock( $order_id ) ) {
            if ( ! ( $order instanceof WC_Order ) ) {
                $order = wc_get_order( $order_id );
            }
            if ( $order ) {
                $order->add_order_note( '⚠️ Αυτόματη δημιουργία voucher παραλείφθηκε: δημιουργείται ήδη voucher (ταυτόχρονη ενέργεια).' );
            }
            return;
        }

        try {
            $this->auto_create_voucher( $order_id, $new_status );
        } finally {
            CC_Shipment_Builder::release_voucher_lock( $order_id );
        }
    }

    /**
     * Η δημιουργία του maybe_auto_create_voucher_on_status_change(), με το
     * κλείδωμα ήδη πιασμένο.
     */
    private function auto_create_voucher( $order_id, $new_status ) {
        // Φρέσκια παραγγελία από τη βάση — μπορεί να έγραψε voucher η αίτηση που κρατούσε το κλείδωμα
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $order->read_meta_data( true );

        // Μην ξαναδημιουργήσεις αν υπάρχει ήδη ενεργό (μη ακυρωμένο) voucher
        $existing_voucher = $order->get_meta( '_cc_voucher_number' );
        $is_voided        = $order->get_meta( '_cc_voided' ) === '1';
        if ( $existing_voucher && ! $is_voided ) {
            return;
        }

        // Μόνο για μεθόδους αποστολής που διαχειρίζεται το plugin
        if ( ! CC_Shipment_Builder::is_handled_order( $order ) ) {
            $order->add_order_note( '⚠️ Αυτόματη δημιουργία voucher παραλείφθηκε: η μέθοδος αποστολής (' . ( $order->get_shipping_method() ?: '—' ) . ') δεν διαχειρίζεται από το plugin.' );
            return;
        }

        CC_BoxNow_Checkout::apply_forced( $order ); // κλειδωμένο BOX NOW χωρίς επιλογή → αυτόματη εύρεση (1.6.3)
        $boxnow = ! empty( $order->get_meta( '_boxnow_locker_id' ) )
                  || $order->get_meta( '_boxnow_delivery_mode' ) === 'auto';

        // BOX NOW δεν υποστηρίζει αντικαταβολή — μην προσπαθήσεις αυτόματη δημιουργία σε αυτή την περίπτωση
        if ( $boxnow && $order->get_payment_method() === 'cod' ) {
            $order->add_order_note( '⚠️ Αυτόματη δημιουργία voucher παραλείφθηκε: το BOX NOW δεν υποστηρίζει αντικαταβολή (COD).' );
            return;
        }

        $service_type  = 'next_day';
        $return_option = 'none';
        $at_station    = ! $boxnow && CC_Station_Checkout::order_wants( $order );

        $builder = new CC_Shipment_Builder( $order, array(), 1 );

        $point_check = $builder->use_pickup_point( CC_Pickup_Points::get_default_code() );
        if ( is_wp_error( $point_check ) ) {
            $order->add_order_note( '⚠️ Αυτόματη δημιουργία voucher παραλείφθηκε: ' . $point_check->get_error_message() );
            return;
        }

        $settings_check = $builder->validate_settings();
        if ( is_wp_error( $settings_check ) ) {
            $order->add_order_note( '⚠️ Αυτόματη δημιουργία voucher παραλείφθηκε: ' . $settings_check->get_error_message() );
            return;
        }

        $order_check = $builder->validate_order();
        if ( is_wp_error( $order_check ) ) {
            $order->add_order_note( '⚠️ Αυτόματη δημιουργία voucher παραλείφθηκε: ' . $order_check->get_error_message() );
            return;
        }

        $options_check = $builder->validate_options( $service_type, $boxnow, $at_station );
        if ( is_wp_error( $options_check ) ) {
            $order->add_order_note( '⚠️ Αυτόματη δημιουργία voucher παραλείφθηκε: ' . $options_check->get_error_message() );
            return;
        }

        $payload = $builder->build_payload( $service_type, $boxnow, $return_option, $at_station );

        $api    = new CC_API();
        $result = $api->create_shipment( $payload );

        if ( is_wp_error( $result ) ) {
            $order->add_order_note( '❌ Αυτόματη δημιουργία voucher απέτυχε: ' . $result->get_error_message() );
            return;
        }

        $voucher_number  = $result['ShipmentNumber'] ?? '';
        $tracking_number = isset( $result['TrackingNumbers'][0] ) ? $result['TrackingNumbers'][0] : $voucher_number;

        if ( empty( $voucher_number ) ) {
            $api_message = $result['Errors'][0]['Message']
                ?? $result['ErrorMessage']
                ?? $result['Message']
                ?? 'Το API δεν επέστρεψε ShipmentNumber';
            $order->add_order_note( '❌ Αυτόματη δημιουργία voucher απέτυχε: ' . $api_message );
            return;
        }

        // Καθάρισμα παλιών δεδομένων ακύρωσης αν ξαναδημιουργείται μετά από void
        if ( $is_voided ) {
            $order->delete_meta_data( '_cc_voided' );
            $order->delete_meta_data( '_cc_voided_at' );
            $order->delete_meta_data( '_cc_shipment_status' );
            $order->delete_meta_data( '_cc_shipment_status_desc' );
            $order->delete_meta_data( '_cc_shipment_action_code' );
            $order->delete_meta_data( '_cc_status_updated_at' );
        }

        $builder->save_pickup_point_meta();
        $order->update_meta_data( '_cc_voucher_number', $voucher_number );
        $order->update_meta_data( '_cc_tracking_number', $tracking_number );
        $order->update_meta_data( '_cc_service_type', $service_type );
        $order->update_meta_data( '_cc_boxnow', $boxnow ? '1' : '0' );
        $order->update_meta_data( CC_Station_Checkout::META, $at_station ? '1' : '0' );
        $order->update_meta_data( '_cc_return_option', $return_option );
        $order->update_meta_data( '_cc_created_at', current_time( 'mysql' ) );
        $order->delete_meta_data( '_cc_picked_up_at' ); // νέο voucher: η παραλαβή μετράει ξανά
        $order->save();

        $status_label = function_exists( 'wc_get_order_status_name' )
            ? wc_get_order_status_name( $new_status )
            : $new_status;

        $order->add_order_note( sprintf(
            '🤖 Αυτόματη δημιουργία voucher (κατάσταση → %s): %s | Υπηρεσία: Επόμενη Μέρα%s%s',
            $status_label,
            $voucher_number,
            $boxnow ? ' + BOX NOW' : ( $at_station ? ' + Παραλαβή από κατάστημα' : '' ),
            $builder->pickup_point_note()
        ) );
    }

    private function get_requested_locker_code( $order ) {
        if ( $order->get_meta( '_boxnow_delivery_mode' ) === 'pick' ) {
            return $order->get_meta( '_boxnow_locker_id' );
        }
        return '';
    }

    /**
     * Handle PDF voucher download - opens in new tab
     */
    public function download_voucher_pdf() {
        $order_id = isset( $_GET['order_id'] ) ? intval( $_GET['order_id'] ) : 0;

        if ( ! $order_id || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( $_GET['_wpnonce'], 'cc_download_voucher_' . $order_id ) ) {
            wp_die( 'Invalid request' );
        }

        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_die( 'Unauthorized' );
        }

        $order = wc_get_order( $order_id );

        if ( ! $order ) {
            wp_die( 'Order not found' );
        }

        // Check if we're printing the return voucher or the main one
        $voucher_type = isset( $_GET['type'] ) && $_GET['type'] === 'return' ? 'return' : 'main';

        if ( $voucher_type === 'return' ) {
            $awb = $order->get_meta( '_cc_return_awb' );
            if ( empty( $awb ) ) {
                wp_die( 'Δεν υπάρχει επιστροφικό voucher για αυτή την παραγγελία' );
            }
        } else {
            $main_awb = $order->get_meta( '_cc_voucher_number' );
            if ( empty( $main_awb ) ) {
                wp_die( 'Δεν υπάρχει voucher για αυτή την παραγγελία' );
            }
            $return_awb = $order->get_meta( '_cc_return_awb' );
            $awb = ! empty( $return_awb ) ? array( $main_awb, $return_awb ) : $main_awb;
        }

        $is_boxnow = $order->get_meta( '_cc_boxnow' ) === '1';

        // Διαβάζουμε από τις ρυθμίσεις
        if ( $is_boxnow ) {
            $raw_template = get_option( 'cc_wc_print_template_boxnow', 'singlepdf_100x150_4up' );
        } else {
            $raw_template = get_option( 'cc_wc_print_template', 'pdf' );
        }

        // singlepdf_100x150_4up είναι custom — στέλνουμε singlepdf_100x150 στο API
        // αλλά μετά κάνουμε arrange_4up() με FPDI
        $use_4up  = ( $raw_template === 'singlepdf_100x150_4up' );
        $template = $use_4up ? 'singlepdf_100x150' : $raw_template;

        $api = new CC_API();
        $pdf = $api->get_voucher_pdf( $awb, $template );

        if ( is_wp_error( $pdf ) ) {
            wp_die( 'Σφάλμα λήψης voucher: ' . esc_html( $pdf->get_error_message() ) );
        }

        // Αν είναι 4up layout, κάνε arrange με FPDI
        if ( $use_4up ) {
            $arranged = CC_PDF_Scaler::arrange_4up( $pdf );
            if ( ! is_wp_error( $arranged ) ) {
                $pdf = $arranged;
            }
        }

        // Scale για κανονικά (pdf / clean)
        if ( in_array( $template, array( 'pdf', 'clean' ), true ) ) {
            $scaled = CC_PDF_Scaler::scale_pdf( $pdf, 0.95 );
            if ( ! is_wp_error( $scaled ) ) {
                $pdf = $scaled;
            }
        }

        $scaled_pdf = $pdf;

        // Stream PDF to browser - inline display in new tab
        nocache_headers();
        header( 'Content-Type: application/pdf' );
        $filename_awb = is_array( $awb ) ? implode( '-', $awb ) : $awb;
        header( 'Content-Disposition: inline; filename="voucher-' . sanitize_file_name( $filename_awb ) . '.pdf"' );
        header( 'Content-Length: ' . strlen( $scaled_pdf ) );

        echo $scaled_pdf;
        exit;
    }

    /**
     * AJAX handler for voiding a shipment
     */
    public function ajax_void_shipment() {
        if ( ! check_ajax_referer( 'cc_create_voucher_nonce', 'nonce', false ) ) {
            wp_send_json_error( array( 'message' => 'Invalid nonce' ) );
        }

        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( array( 'message' => 'Unauthorized' ) );
        }

        $order_id = isset( $_POST['order_id'] ) ? intval( $_POST['order_id'] ) : 0;

        if ( ! $order_id ) {
            wp_send_json_error( array( 'message' => 'Missing order ID' ) );
        }

        $order = wc_get_order( $order_id );

        if ( ! $order ) {
            wp_send_json_error( array( 'message' => 'Order not found' ) );
        }

        $awb = $order->get_meta( '_cc_voucher_number' );

        if ( empty( $awb ) ) {
            wp_send_json_error( array( 'message' => 'Δεν υπάρχει voucher για ακύρωση' ) );
        }

        if ( $order->get_meta( '_cc_voided' ) === '1' ) {
            wp_send_json_error( array( 'message' => 'Η αποστολή έχει ήδη ακυρωθεί' ) );
        }

        $api    = new CC_API();
        $result = $api->void_shipment( $awb );

        if ( is_wp_error( $result ) ) {
            $order->add_order_note( '❌ Αποτυχία ακύρωσης: ' . $result->get_error_message() );
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }

        $order->update_meta_data( '_cc_voided', '1' );
        $order->update_meta_data( '_cc_voided_at', current_time( 'mysql' ) );
        $order->save();

        $order->add_order_note( '❌ Αποστολή ακυρώθηκε: ' . $awb );

        wp_send_json_success( array(
            'message' => 'Η αποστολή ' . $awb . ' ακυρώθηκε επιτυχώς',
        ) );
    }

    /**
     * Προσθέτει στήλη "Tracking" στη λίστα παραγγελιών
     */
    public function add_tracking_column( $columns ) {
        $new = array();
        foreach ( $columns as $key => $label ) {
            $new[ $key ] = $label;
            if ( $key === 'order_status' ) {
                $new['cc_tracking'] = '🚚 Tracking';
            }
        }
        return $new;
    }

    /**
     * Εμφανίζει το tracking link στη στήλη — legacy UI
     *
     * @param string $column  Όνομα στήλης
     * @param int    $post_id Post ID της παραγγελίας
     */
    public function render_tracking_column( $column, $post_id ) {
        if ( $column !== 'cc_tracking' ) {
            return;
        }
        $order = wc_get_order( $post_id );
        if ( $order ) {
            $this->output_tracking_cell( $order );
        }
    }

    /**
     * Εμφανίζει το tracking link στη στήλη — HPOS UI
     *
     * @param string   $column Όνομα στήλης
     * @param WC_Order $order  Η παραγγελία
     */
    public function render_tracking_column_hpos( $column, $order ) {
        if ( $column !== 'cc_tracking' ) {
            return;
        }
        $this->output_tracking_cell( $order );
    }

    /**
     * Παράγει το HTML του tracking link (κοινό και για τις δύο UIs)
     */
    private function output_tracking_cell( $order ) {
        $voucher  = $order->get_meta( '_cc_voucher_number' );
        $is_voided = $order->get_meta( '_cc_voided' ) === '1';

        if ( empty( $voucher ) ) {
            echo '<span style="color:#aaa;">—</span>';
            return;
        }

        $tracking_url_template = get_option( 'cc_wc_tracking_url', 'https://www.courier.gr/track/result?tracknr={{tracking}}' );
        $tracking_url = str_replace( '{{tracking}}', rawurlencode( $voucher ), $tracking_url_template );

        if ( $is_voided ) {
            echo '<del style="color:#aaa; font-size:12px;">' . esc_html( $voucher ) . '</del>';
            return;
        }

        printf(
            '<a href="%s" target="_blank" rel="noopener" style="font-size:12px; white-space:nowrap;">%s&nbsp;↗</a>',
            esc_url( $tracking_url ),
            esc_html( $voucher )
        );

        // BOX NOW Parcel ID — υπάρχει μόνο σε αποστολές BOX NOW.
        // Όπως και στο meta box, εμφανίζεται μόνο σε ενεργή αποστολή.
        $boxnow_outbound = $order->get_meta( '_cc_boxnow_outbound' );
        if ( ! empty( $boxnow_outbound ) ) {
            printf(
                '<br><span style="font-size:11px; color:#666; white-space:nowrap;">📦 %s</span>',
                esc_html( $boxnow_outbound )
            );
        }
    }

    /**
     * AJAX handler for manual status update
     */
    public function ajax_update_status() {
        if ( ! check_ajax_referer( 'cc_create_voucher_nonce', 'nonce', false ) ) {
            wp_send_json_error( array( 'message' => 'Invalid nonce' ) );
        }

        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( array( 'message' => 'Unauthorized' ) );
        }

        $order_id = isset( $_POST['order_id'] ) ? intval( $_POST['order_id'] ) : 0;

        if ( ! $order_id ) {
            wp_send_json_error( array( 'message' => 'Missing order ID' ) );
        }

        $order = wc_get_order( $order_id );

        if ( ! $order ) {
            wp_send_json_error( array( 'message' => 'Order not found' ) );
        }

        $awb = $order->get_meta( '_cc_voucher_number' );

        if ( empty( $awb ) ) {
            wp_send_json_error( array( 'message' => 'Δεν υπάρχει voucher' ) );
        }

        // Έλεγχος rate limit (60 λεπτά ανά αποστολή)
        $rate_check = CC_Status_Tracker::check_rate_limit( $order );
        if ( ! $rate_check['allowed'] ) {
            wp_send_json_error( array(
                'message' => sprintf(
                    'Η αποστολή ενημερώθηκε %s. Δοκιμάστε ξανά σε %d λεπτά.',
                    $rate_check['last_updated_human'],
                    $rate_check['minutes_remaining']
                ),
                'rate_limited'      => true,
                'minutes_remaining' => $rate_check['minutes_remaining'],
            ) );
        }

        $api    = new CC_API();
        $result = $api->get_shipment_details( $awb );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }

        // Το ShipmentInfo της αποστολής με αυτό το AWB (η απάντηση περιέχει και τις επιστροφές)
        $status_code = '';
        $status_desc = '';
        $action_code = '';

        $info = CC_API::pick_shipment_info( $result, $awb );
        if ( null !== $info ) {
            $status_code = (string) ( $info['ShipmentStatus'] ?? '' );
            $status_desc = $info['ShipmentStatusDesc'] ?? '';
            $action_code = $info['CollectionStatus'] ?? '';
        }

        if ( empty( $status_code ) && empty( $status_desc ) ) {
            wp_send_json_error( array( 'message' => 'Δεν βρέθηκε status στο API response.' ) );
        }

        // Save status to order meta (+ σημείωση, τελικό status, ολοκλήρωση παραγγελίας)
        CC_Status_Tracker::apply_status( $order, $status_code, $status_desc, $action_code, 'manual', (array) $info );

        $message = $status_desc ?: "Status: $status_code";
        if ( $action_code ) {
            $message .= " (Action: $action_code)";
        }

        // Σημείωσε ότι έγινε check τώρα για να ενεργοποιηθεί το rate limit
        CC_Status_Tracker::mark_check_now( $order );

        wp_send_json_success( array(
            'message'     => $message,
            'status_code' => $status_code,
            'status_desc' => $status_desc,
            'action_code' => $action_code,
        ) );
    }

    /**
     * AJAX handler to remove BOX NOW selection from an order
     */
    public function ajax_remove_boxnow() {
        $order_id = isset( $_POST['order_id'] ) ? intval( $_POST['order_id'] ) : 0;

        if ( ! $order_id || ! isset( $_POST['nonce'] ) ||
             ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'cc_remove_boxnow_' . $order_id ) ) {
            wp_send_json_error( array( 'message' => 'Σφάλμα ασφαλείας.' ) );
        }

        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( array( 'message' => 'Unauthorized' ) );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( array( 'message' => 'Order not found' ) );
        }

        // «none» κρατά την απόφαση του εμπόρου: το κλειδωμένο BOX NOW δεν το ξαναβάζει (1.6.3)
        $order->update_meta_data( '_boxnow_delivery_mode', 'none' );
        $order->delete_meta_data( '_boxnow_locker_id' );
        $order->delete_meta_data( '_boxnow_locker_code' );
        $order->delete_meta_data( '_boxnow_locker_name' );
        $order->delete_meta_data( '_boxnow_locker_country' );
        $order->save();

        $order->add_order_note( '↩️ Η επιλογή BOX NOW αφαιρέθηκε από τον merchant. Η παραγγελία θα αποσταλεί ως κανονική αποστολή.' );

        wp_send_json_success( array( 'message' => 'Η επιλογή BOX NOW αφαιρέθηκε.' ) );
    }

    /**
     * AJAX: ο merchant άλλαξε (ή διάλεξε) BOX NOW locker από τον χάρτη — αποθήκευση στην παραγγελία.
     * Με ενεργό voucher όχι: πρώτα ακύρωση της αποστολής.
     */
    public function ajax_set_boxnow_locker() {
        if ( ! check_ajax_referer( 'cc_create_voucher_nonce', 'nonce', false ) ) {
            wp_send_json_error( array( 'message' => 'Invalid nonce' ) );
        }

        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( array( 'message' => 'Unauthorized' ) );
        }

        $order_id = isset( $_POST['order_id'] ) ? intval( $_POST['order_id'] ) : 0;
        $order    = $order_id ? wc_get_order( $order_id ) : false;
        if ( ! $order ) {
            wp_send_json_error( array( 'message' => 'Order not found' ) );
        }

        if ( $order->get_meta( '_cc_voucher_number' ) && $order->get_meta( '_cc_voided' ) !== '1' ) {
            wp_send_json_error( array( 'message' => 'Υπάρχει ενεργό voucher. Ακυρώστε πρώτα την αποστολή και μετά αλλάξτε locker.' ) );
        }

        $locker = $this->posted_locker();
        if ( ! $locker ) {
            wp_send_json_error( array( 'message' => 'Δεν επιλέχθηκε locker.' ) );
        }

        $old = $order->get_meta( '_boxnow_locker_name' ) ?: $order->get_meta( '_boxnow_locker_id' );
        if ( '' === (string) $old ) {
            $old = $order->get_meta( '_boxnow_delivery_mode' ) === 'auto' ? 'Αυτόματη εύρεση' : '—';
        }

        $this->apply_locker( $order, $locker );
        $order->save();

        $order->add_order_note( sprintf(
            '📦 Το BOX NOW locker άλλαξε από τον merchant: %s → %s (ID: %s)',
            $old,
            $locker['name'] ?: $locker['id'],
            $locker['id']
        ) );

        wp_send_json_success( array( 'message' => 'Το locker άλλαξε: ' . ( $locker['name'] ?: $locker['id'] ) ) );
    }
}