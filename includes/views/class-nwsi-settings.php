<?php
if ( !defined( "ABSPATH" ) ) {
  exit;
}

if ( !class_exists( "NWSI_Settings" ) ) {
  class NWSI_Settings extends WC_Integration {

    /**
     * @var NWSI_Salesforce_Object_Manager
     */
    private $sf;

    /**
     * @var NWSI_DB
     */
    private $db;

    /**
     * @var NWSI_Relationships_Table
     */
    private $relationships_table;

    /**
     * @var NWSI_Relationships_Form
     */
    private $relationship_form;

    /**
     * @var NWSI_Utility
     */
    private $utility;

    /**
     * @var NWSI_Admin_Notice
     */
    private $admin_notice;

    /**
     * Class constructor, initialize attributes values and process requests if any.
     */
    public function __construct() {
      require_once ( "class-nwsi-relationship-form.php" );
      require_once ( "class-nwsi-relationships-table.php" );
      require_once ( "class-nwsi-admin-notice.php" );
      require_once ( NWSI_DIR_PATH . "includes/controllers/core/class-nwsi-db.php" );
      require_once ( NWSI_DIR_PATH . "includes/controllers/utilites/class-nwsi-utility.php" );

      global $woocommerce;

      $this->init();
      $this->process_requests();
    }

    /**
     * Initialize class attributes.
     */
    public function init() {
      $this->id           = "nwsi";
      $this->method_title = __( "Salesforce", "woocommerce-integration-nwsi" );

      $this->sf                = new NWSI_Salesforce_Object_Manager();
      $this->relationship_form = new NWSI_Relationships_Form( $this->sf );
      $this->db                = new NWSI_DB();
      $this->utility           = new NWSI_Utility();
      $this->admin_notice      = new NWSI_Admin_Notice();
    }

    /**
     * Process GET and POST requests.
     */
    private function process_requests() {
      // WooCommerce constructs integrations on every request, so only act on
      // requests to this plugin's settings section from a shop manager.
      if ( !$this->is_settings_request() ) {
        return;
      }

      if ( !array_key_exists( "rel", $_GET ) ) {

        if ( !empty( $_POST["save"] ) && $this->is_valid_settings_nonce() ) {

          if ( array_key_exists( "woocommerce_nwsi_consumer_secret", $_POST )
            && array_key_exists( "woocommerce_nwsi_consumer_key", $_POST ) ) {

            $this->update_additional_settings( wp_unslash( $_POST ) );

            $redirect_uri = $this->sf->redirect_to_salesforce(
              sanitize_text_field( wp_unslash( $_POST["woocommerce_nwsi_consumer_key"] ) ),
              sanitize_text_field( wp_unslash( $_POST["woocommerce_nwsi_consumer_secret"] ) )
            );

            if ( !empty( $redirect_uri ) ) {
              header( "Location: " . $redirect_uri );
            }

          }
        }

        if ( array_key_exists( "code", $_GET ) && !empty( $_GET["code"] ) ) {
          $state = isset( $_GET["state"] ) ? sanitize_text_field( wp_unslash( $_GET["state"] ) ) : "";
          if ( !wp_verify_nonce( $state, NWSI_Salesforce_Token_Manager::OAUTH_STATE_ACTION ) ) {
            wp_die( esc_html__( "Salesforce authorization could not be verified, please try again.", "woocommerce-integration-nwsi" ), 403 );
          }
          $redirect_uri = $this->obtain_access_token( sanitize_text_field( wp_unslash( $_GET["code"] ) ) );
          header( "Location: " . $redirect_uri );
        }

        $this->init_form_fields();
        $this->init_settings();

        if ( array_key_exists( "status", $_GET ) && !empty( $_GET["status"] ) ) {
          if ( !empty( $_GET["source"] ) && $_GET["source"] == "access_token" ) {
            $this->admin_notice->display_access_token_notice( $_GET["status"] );
          } else {
            $this->admin_notice->display_relationship_notice( $_GET["status"] );
          }
        }

        add_action( "woocommerce_update_options_integration_" . $this->id, array( $this, "process_admin_options" ) );
      } else if ( !empty( $_GET["rel"] ) && !empty( $_POST ) && $this->is_valid_settings_nonce() ) {

        $status = $this->manage_relationship_process( sanitize_key( $_GET["rel"] ) );
        $redirect_uri = add_query_arg( "status", $status, $this->get_settings_url() );

        header( "Location: " . $redirect_uri );
      }
    }

    /**
     * Return true if the current request is for this plugin's settings section
     * and the user may manage WooCommerce.
     *
     * @return boolean
     */
    private function is_settings_request() {
      return is_admin()
        && isset( $_GET["page"], $_GET["tab"], $_GET["section"] )
        && $_GET["page"] === "wc-settings"
        && $_GET["tab"] === "integration"
        && $_GET["section"] === $this->id
        && current_user_can( "manage_woocommerce" );
    }

    /**
     * Return true if the request carries the WooCommerce settings form nonce.
     *
     * @return boolean
     */
    private function is_valid_settings_nonce() {
      $nonce = isset( $_POST["_wpnonce"] ) ? sanitize_text_field( wp_unslash( $_POST["_wpnonce"] ) ) : "";
      return (bool) wp_verify_nonce( $nonce, "woocommerce-settings" );
    }

    /**
     * Return a Salesforce API name (object or field) with anything other than
     * letters, digits and underscores removed. Case is preserved.
     *
     * @param string $name
     * @return string
     */
    private function sanitize_sf_name( $name ) {
      return preg_replace( "/[^A-Za-z0-9_]/", "", (string) $name );
    }

    /**
     * Return the URL of this plugin's settings section.
     *
     * @return string
     */
    private function get_settings_url() {
      return add_query_arg(
        array( "page" => "wc-settings", "tab" => "integration", "section" => $this->id ),
        admin_url( "admin.php", "https" )
      );
    }

    /**
     * Update options such as automatic order sync and login URL.
     *
     * @param array $data Usually $_POST.
     */
    private function update_additional_settings( $data ) {
      // update automatic order sync option
      if ( empty( $data["automatic_order_sync"] ) ) {
        write_log ( 'Switching off woocommerce_nwsi_automatic_order_sync');

        update_option( "woocommerce_nwsi_automatic_order_sync", "0" );
      } else {
        write_log ( 'Switching ON woocommerce_nwsi_automatic_order_sync');

        update_option( "woocommerce_nwsi_automatic_order_sync", "1" );
      }
      // update login url
      if ( !empty( $data["woocommerce_nwsi_login_url"] ) ) {
        $login_url = rtrim( trim( $data["woocommerce_nwsi_login_url"] ), "/" );
        if ( NWSI_Salesforce_Token_Manager::is_salesforce_url( $login_url ) ) {
          $this->sf->set_login_uri( $login_url );
          update_option( "woocommerce_nwsi_login_url", $login_url );
        } else {
          add_action( "admin_notices", array( $this->admin_notice, "display_login_url_error" ) );
        }
      }
    }

    /**
     * Save new or update existing relationship.
     *
     * @param string $rel_type  Type of relationship (new or existing).
     * @return string           Status.
     */
    private function manage_relationship_process( $rel_type ) {
      $status = "";

      if ( $rel_type == "new" ) {
        $response = $this->db->save_new_relationship(
          sanitize_text_field( wp_unslash( $_GET["from"] ?? "" ) ),
          sanitize_text_field( wp_unslash( $_GET["from_label"] ?? "" ) ),
          $this->sanitize_sf_name( wp_unslash( $_GET["to"] ?? "" ) ),
          sanitize_text_field( wp_unslash( $_GET["to_label"] ?? "" ) ),
          wp_unslash( $_POST )
        );
        if ( $response ) {
          $status = "rel_new_success";
        } else {
          $status = "rel_new_fail";
        }
      } else if ( $rel_type == "existing" ) {
        $response = $this->db->update_relationship( sanitize_key( $_GET["key"] ?? "" ), wp_unslash( $_POST ) );
        if ( $response ) {
          $status = "rel_edit_success";
        } else {
          $status = "rel_edit_fail";
        }
      }
      return $status;
    }

    /**
     * Obtain access token and display corresponding admin notice.
     *
     * @param string $code  Obtained after user login.
     * @return string       Redirect URL.
     */
    private function obtain_access_token( $code ) {
      $status = $this->sf->get_access_token( $code );

      return add_query_arg(
        array( "status" => $status, "source" => "access_token" ),
        $this->get_settings_url()
      );
    }

    /**
     * Display form for choosing Salesforce and WooCommerce objects for
     * new relationship.
     */
    private function display_add_new_relationship_form() {
      $sf_objects = $this->sf->get_all_objects();
      ?>
      <table class="form-table" id="nwsi-new-relationship-form" >
        <tbody>
          <tr valign="top" >
            <th scope="row" class="titledesc">
              <label for="nwsi-rel-to-sf">Salesforce</label>
            </th>
            <td class="forminp">
              <select id="nwsi-rel-to-sf">
                <?php foreach( $sf_objects["sobjects"] as $sf_object ): ?>
                  <?php if( !$sf_object["deprecatedAndHidden"] && $sf_object["createable"] && $sf_object["updateable"] && $sf_object["deletable"] ): ?>
                    <option value="<?php echo $sf_object["name"]; ?>"><?php echo $sf_object["label"] . " (" . $sf_object["keyPrefix"] . ")"; ?></option>
                  <?php endif; ?>
                <?php endforeach; ?>
              </select>
          </td>
          </tr>
          <tr valign="top">
            <th scope="row" class="titledesc">
              <label for="nwsi-rel-from-wc">WooCommerce</label>
            </th>
            <td class="forminp">
              <select id="nwsi-rel-from-wc">
                <option value="order">
                  <?php _e( "Order", "woocommerce-integration-nwsi" ); ?>
                </option>
                <option value="order_item">
                  <?php _e( "Order Item", "woocommerce-integration-nwsi" ); ?>
                </option>
                <option value="product">
                  <?php _e( "Product", "woocommerce-integration-nwsi" ); ?>
                </option>
              </select>
            </td>
          </tr>
          <tr>
            <th id="nwsi-add-new-rel-wrapper">
              <button id="nwsi-add-new-rel" class="button button-primary">
                + <?php _e( "Add", "woocommerce-integration-nwsi" ); ?>
              </button>
            </th>
          </tr>
        </tbody>
      </table>
      <?php
    }

    /**
     * Echo checkboxes for managing automatic order and product sync.
     */
    private function display_automatic_sync_settings() {
      $is_checked = "";
      if ( !empty( get_option( "woocommerce_nwsi_automatic_order_sync" ) ) ) {
        $is_checked = "checked";
      }
      ?>
      <div id="nwsi-sync-settings" >
        <label for="automatic-order-sync"><?php _e( "Automatic order sync", "woocommerce-integration-nwsi" ); ?></label>
        <input id="automatic-order-sync" name="automatic_order_sync" type="checkbox" <?php echo $is_checked; ?> />
      </div>
      <?php
    }

    /**
     * Echo default settings page for this plugin.
     */
    private function display_default_settings_page() {
      ?>
      <hr/>
      <h3><?php _e( "New relationship", "woocommerce-integration-nwsi" ); ?></h3>
      <?php $this->display_add_new_relationship_form(); ?>

      <hr/>
      <h3><?php _e( "Relationships", "woocommerce-integration-nwsi" ); ?></h3>
      <?php $this->display_automatic_sync_settings(); ?>
      <br/>
      <div id="nwsi-rels">
        <?php
        $this->relationships_table = new NWSI_Relationships_Table();
        $this->relationships_table->process_bulk_action();
        $relationships = $this->db->get_relationships();

        $date_time_format = get_option( "date_format" ) . " " . get_option( "time_format" );
        $data = array();
        foreach( $relationships as $relationship ) {
          $temp = array();

          $temp["id"]           = $relationship->id;
          $temp["date-created"] = date( $date_time_format, strtotime( $relationship->date_created ) );
          $temp["date-updated"] = date( $date_time_format, strtotime( $relationship->date_updated ) );
          $temp["active"]       = ( intval( $relationship->active ) == 1 ) ? "Yes" : ((intval( $relationship->active ) == 2) ? "Read-only" : "No" );
          $temp["relationship"] = "<a href='" . admin_url("admin.php", "https")
          . "?page=wc-settings&tab=integration&section=nwsi"
          . "&rel=existing&key=" . $relationship->hash_key . "'>" . "<b>"
          . $relationship->to_object_label . " - " . $relationship->from_object_label . "</b> </a>";

          array_push( $data, $temp );
        }

        $this->relationships_table->set_items( $data );
        $this->relationships_table->prepare_items();
        $this->relationships_table->display();

        ?>
      </div>
      <br/>
      <?php
    }

    /**
     * Setup the gateway settings screen.
     *
     * @override
     */
    public function admin_options() {
      if ( array_key_exists( "rel", $_GET ) && !empty( $_GET["rel"] ) ) {
        if ( array_key_exists( "from", $_GET ) && !empty( $_GET["from"] ) &&
            array_key_exists( "to", $_GET ) && !empty( $_GET["to"] ) ) {

          // form for new relationship
          if ( array_key_exists( "from_label", $_GET ) && !empty( $_GET["from_label"] ) &&
              array_key_exists( "to_label", $_GET ) && !empty( $_GET["to_label"] ) ) {
            $from_label = sanitize_text_field( wp_unslash( $_GET["from_label"] ) );
            $to_label   = sanitize_text_field( wp_unslash( $_GET["to_label"] ) );
          } else {
            $from_label = sanitize_text_field( wp_unslash( $_GET["from"] ) );
            $to_label   = sanitize_text_field( wp_unslash( $_GET["to"] ) );
          }

          $this->relationship_form->display_blank(
            sanitize_text_field( wp_unslash( $_GET["from"] ) ), $from_label,
            $this->sanitize_sf_name( wp_unslash( $_GET["to"] ) ), $to_label
          );

        } else if ( array_key_exists( "key", $_GET ) && !empty( $_GET["key"] ) ) {
          // form for already existing relationship
          $this->relationship_form->display_existing( $this->db->get_relationship_by_key( sanitize_key( $_GET["key"] ) ) );
        }

      } else {
        // default view
        parent::admin_options();
        $this->display_additional_settings_fields();

        if ( $this->sf->has_access_token() ) {
          $this->display_default_settings_page();

          wp_enqueue_script( "nwsi-settings-js", plugins_url("../js/nwsi-settings.js", __FILE__ ), array( "jquery" ) );
          wp_localize_script( "nwsi-settings-js", "ajaxObject", array( "url" => admin_url( "admin-ajax.php" ) ) );
        }
      }
    }

    /**
     * Echo HTML for additional settings fields such as callback and login URL
     */
    private function display_additional_settings_fields() {
      $login_url = get_option( "woocommerce_nwsi_login_url" );
      if ( !$login_url ) {
        $login_url = "";
      }
      ?>
      <table class="form-table">
        <tr valign="top">
          <th scope="row" class="titledesc">
            <label for="woocommerce_nwsi_login_url"><?php _e( "Login URL", "woocommerce-integration-nwsi" ); ?></label>
          </th>
          <td class="forminp">
            <fieldset>
              <legend class="screen-reader-text"><span><?php _e( "Login URL", "woocommerce-integration-nwsi" ); ?></span></legend>
              <input class="input-text regular-input" id="woocommerce_nwsi_login_url" name="woocommerce_nwsi_login_url" type="text" value="<?php echo $login_url; ?>" >
            </fieldset>
          </td>
        </tr>
        <tr valign="top">
          <th scope="row" class="titledesc">
            <label for="woocommerce_nwsi_callback_url"><?php _e( "Callback URL", "woocommerce-integration-nwsi" ); ?></label>
          </th>
          <td class="forminp">
            <fieldset>
              <legend class="screen-reader-text"><span><?php _e( "Callback URL", "woocommerce-integration-nwsi" ); ?></span></legend>
              <input class="input-text regular-input" id="woocommerce_nwsi_callback_url" type="text" disabled value="<?php echo admin_url(esc_attr__("admin.php?page=wc-settings&tab=integration&section=nwsi"), "https"); ?>" >
            </fieldset>
          </td>
        </tr>
      </table>
      <?php
    }

    /**
     * Define settings form fields
     * @override
     */
    public function init_form_fields() {
      $this->form_fields = array(
        "consumer_key" => array(
          "title"   => __( "Consumer key", "woocommerce-integration-nwsi" ),
          "type"    => "text",
          "default" => ""
        ),
        "consumer_secret" => array(
          "title"   => __( "Consumer secret", "woocommerce-integration-nwsi" ),
          "type"    => "password",
          "default" => ""
        )
      );
    }

  }
}

if ( ! function_exists('write_log')) {
  function write_log ( $log )  {
     if ( is_array( $log ) || is_object( $log ) ) {
        error_log( print_r( $log, true ) );
     } else {
        error_log( wp_get_current_user()->data->user_login .' ('. wp_get_current_user()->data->ID . '): ' . $log );
     }
  }
}