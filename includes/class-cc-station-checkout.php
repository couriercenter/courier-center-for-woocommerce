<?php
/**
 * Παραλαβή από κατάστημα Courier Center (IsDeliveryAtStation στο API).
 *
 * Ο έμπορος την επιλέγει πάντα στη δημιουργία voucher. Με τη ρύθμιση OPTION την επιλέγει και ο πελάτης
 * στο checkout. Η επιλογή μένει στην παραγγελία (META), ώστε να τη διαβάζουν χειροκίνητη, μαζική και
 * αυτόματη δημιουργία. Ποιο κατάστημα είναι το βρίσκει το API από τον ΤΚ.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class CC_Station_Checkout {

    const OPTION  = 'cc_wc_station_checkout_enabled';
    const META    = '_cc_delivery_at_station';
    const SESSION = 'cc_station_selected';

    /** Μέθοδοι παραλαβής από το ίδιο το eshop: δεν στέλνεται τίποτα με courier. */
    const LOCAL_PICKUP_METHODS = array( 'local_pickup', 'pickup_location' );

    public function __construct() {
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );

        // Classic checkout
        add_action( 'woocommerce_review_order_after_shipping', array( $this, 'render_classic' ), 11 );
        add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'save_classic' ), 20 );

        // Block checkout
        add_action( 'wp_footer', array( $this, 'render_block' ) );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'save_block' ), 20, 1 );
        add_action( 'woocommerce_cart_emptied', array( $this, 'clear_session' ) );
        add_action( 'wp_ajax_cc_station_save_session', array( $this, 'ajax_save_session' ) );
        add_action( 'wp_ajax_nopriv_cc_station_save_session', array( $this, 'ajax_save_session' ) );
    }

    public static function is_enabled() {
        return get_option( self::OPTION, '0' ) === '1';
    }

    /** Έχει η παραγγελία παραλαβή από κατάστημα; (επιλογή πελάτη ή του εμπόρου στο τελευταίο voucher) */
    public static function order_wants( $order ) {
        return $order instanceof WC_Order && '1' === (string) $order->get_meta( self::META );
    }

    /** Ισχύει η επιλογή του πελάτη γι' αυτή την παραγγελία; */
    public static function order_allows( WC_Order $order ) {
        if ( ! self::is_enabled() || 'GR' !== CC_Shipment_Builder::destination_country( $order ) ) {
            return false;
        }
        $methods = $order->get_shipping_methods();
        if ( empty( $methods ) || ! CC_Shipment_Builder::is_handled_order( $order ) ) {
            return false;
        }
        foreach ( $methods as $item ) {
            if ( in_array( $item->get_method_id(), self::LOCAL_PICKUP_METHODS, true ) ) {
                return false;
            }
        }
        return ! CC_BoxNow_Checkout::order_is_boxnow( $order );
    }

    private function is_block_checkout() {
        global $post;
        return $post && has_block( 'woocommerce/checkout', $post->post_content );
    }

    public function enqueue_assets() {
        if ( ! is_checkout() || ! self::is_enabled() ) {
            return;
        }
        wp_enqueue_style( 'cc-boxnow-checkout', CC_WC_PLUGIN_URL . 'assets/css/cc-boxnow-checkout.css', array(), CC_WC_VERSION );
        wp_enqueue_script( 'cc-station-checkout', CC_WC_PLUGIN_URL . 'assets/js/cc-station-checkout.js', array( 'jquery' ), CC_WC_VERSION, true );
        wp_localize_script( 'cc-station-checkout', 'ccStation', array(
            'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
            'nonce'           => wp_create_nonce( 'cc_station_session_nonce' ),
            'isBlockCheckout' => $this->is_block_checkout() ? '1' : '0',
            // Κενό = το plugin διαχειρίζεται όλες τις μεθόδους
            'handledIds'      => array_map( 'strval', array_values( array_filter( array_map( 'absint', (array) get_option( 'cc_wc_handled_shipping_methods', array() ) ) ) ) ),
            'localPickup'     => self::LOCAL_PICKUP_METHODS,
        ) );
    }

    public function render_classic() {
        if ( ! self::is_enabled() || $this->is_block_checkout() ) {
            return;
        }
        ?>
        <tr id="cc-station-row" class="cc-boxnow-addon-row cc-boxnow-shipping-hidden">
            <td colspan="2" class="cc-boxnow-addon-cell"><?php $this->render_inner(); ?></td>
        </tr>
        <?php
    }

    public function render_block() {
        if ( ! is_checkout() || ! self::is_enabled() || ! $this->is_block_checkout() ) {
            return;
        }
        // Η σελίδα ξεκινά ξετσεκαρισμένη: να μην ισχύει επιλογή από προηγούμενη επίσκεψη
        $this->clear_session();
        ?>
        <div id="cc-station-row" class="cc-boxnow-shipping-hidden" style="display:none;"><?php $this->render_inner(); ?></div>
        <?php
    }

    private function render_inner() {
        ?>
        <label class="cc-boxnow-toggle-label cc-station-label">
            <input type="checkbox" id="cc-station-toggle" name="cc_delivery_at_station" value="1">
            <span class="cc-boxnow-toggle-text">
                <strong><?php esc_html_e( 'Παραλαβή από κατάστημα Courier Center', 'courier-center-woocommerce' ); ?></strong><br>
                <?php esc_html_e( 'Θα το παραλάβεις από το κατάστημα που εξυπηρετεί τον ΤΚ σου', 'courier-center-woocommerce' ); ?>
            </span>
        </label>
        <?php
    }

    public function save_classic( $order_id ) {
        // Το nonce του checkout το έχει ήδη ελέγξει το WooCommerce
        $order = wc_get_order( $order_id );
        if ( ! $order || ! self::is_enabled() ) {
            return;
        }
        $this->write( $order, ! empty( $_POST['cc_delivery_at_station'] ) );
        $order->save();
    }

    public function ajax_save_session() {
        if ( ! check_ajax_referer( 'cc_station_session_nonce', 'nonce', false ) || ! WC()->session ) {
            wp_send_json_error();
        }
        WC()->session->set( self::SESSION, ! empty( $_POST['selected'] ) ? '1' : null );
        wp_send_json_success();
    }

    /** Τρέχει μετά το BOX NOW (προτεραιότητα 10), ώστε η παραγγελία να έχει ήδη την επιλογή locker. */
    public function save_block( $order ) {
        if ( WC()->session && self::is_enabled() ) {
            $this->write( $order, '1' === (string) WC()->session->get( self::SESSION ) );
        }
    }

    private function write( WC_Order $order, $selected ) {
        if ( $selected && self::order_allows( $order ) ) {
            $order->update_meta_data( self::META, '1' );
        } else {
            $order->delete_meta_data( self::META );
        }
    }

    public function clear_session() {
        if ( function_exists( 'WC' ) && WC()->session ) {
            WC()->session->set( self::SESSION, null );
        }
    }
}
