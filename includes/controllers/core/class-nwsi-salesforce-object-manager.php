<?php
if ( !defined( "ABSPATH" ) ) {
  exit;
}

if ( !class_exists( "NWSI_Salesforce_Token_Manager" ) ) {
  require_once( "class-nwsi-salesforce-token-manager.php" );
}

if ( !class_exists( "NWSI_Salesforce_Object_Manager" ) ) {
  /**
   * Core class responsible for managing SalesForce objects.
   */
  class NWSI_Salesforce_Object_Manager extends NWSI_Salesforce_Token_Manager {

    /**
     * Salesforce API version used in the plugin.
     *
     * @var string
     */
    private $api_version = "v37.0";

    public function get_existing_object( string $name, array $values, array $unique_sf_fields = array(), bool $no_error_handling = false, array $field_types = array() ) {
      $response["success"] = true;
      // check if object with given unique_sf_field values exists
      if ( !empty( $unique_sf_fields ) ) {
        $get_values = array();
        foreach( $unique_sf_fields as $unique_sf_field ) {
          if ( array_key_exists( $unique_sf_field, $values ) && !empty( $values[ $unique_sf_field ] ) ) {
            $get_values[ $unique_sf_field ] = $values[ $unique_sf_field ];
          }
        }

        if ( !empty( $get_values ) ) {
          $get_object_response = $this->get_object( $name, $get_values, $field_types );
          // if object with the same values of unique field/s exists, return its ID
          if ( $get_object_response["success"] ) {
            return $get_object_response;
          }
        }
      }

      // no keys to search on, or no matching object found
      return $response;
    }

    /**
     * Creates object if it doesn't already exists
     *
     * @param  string  $name                Name of the SF object.
     * @param  array   $values
     * @param  array   $unique_sf_fields    Defaults to empty array.
     * @param  boolean $no_error_handling   Defaults to false.
     * @param  array   $field_types         Salesforce field type by field name. Defaults to empty array.
     * @return array
     */
    public function create_object( string $name, array $values, array $unique_sf_fields = array(), bool $no_error_handling = false, array $field_types = array() ) {
      // check if object with given unique_sf_field values exists
      if ( !empty( $unique_sf_fields ) ) {
        $get_values = array();
        foreach( $unique_sf_fields as $unique_sf_field ) {
          if ( array_key_exists( $unique_sf_field, $values ) && !empty( $values[ $unique_sf_field ] ) ) {
            $get_values[ $unique_sf_field ] = $values[ $unique_sf_field ];
          }
        }

        if ( !empty( $get_values ) ) {
          $get_object_response = $this->get_object( $name, $get_values, $field_types );
          // if object with the same values of unique field/s exists, return his ID
          if ( $get_object_response["success"] ) {
            // if an order exists, delete order's items so they can be added after
            if ( $name === "Order" ) {
              $this->delete_orders_items( $get_object_response["id"] );
            }
            return $get_object_response;
          }
        }
      }

      // post new object
      $url = $this->instance_url . "/services/data/" . $this->api_version . "/sobjects/" . $name;
      $sf_response = $this->get_response( $url, true, "post", json_encode( $values ), "application/json" );

      if ( !$no_error_handling ) {
        $error_response = $this->get_error_status( $sf_response );

        if ( $error_response == "solved" ) {
          $sf_response = $this->get_response( $url, true, "post", json_encode( $values ), "application/json" );
        } else if ( $error_response == "duplicate value" ) {
          // use the record that already holds the unique value, as when the
          // unique field lookup above finds one; otherwise report the error
          $existing_id = $this->get_duplicate_record_id( $sf_response );
          if ( !empty( $existing_id ) ) {
            if ( $name === "Order" ) {
              $this->delete_orders_items( $existing_id );
            }
            return array( "success" => true, "id" => $existing_id );
          }
        } else if ( $error_response == "no standard price" ) {
          $standard_price_book_id = $this->get_standard_price_book_id();

          $values["Pricebook2Id"] = $standard_price_book_id;
          return $this->create_object( $name, $values, $unique_sf_fields, true, $field_types );
        } else if ( $error_response == "failed" ) {
          // do nothing, for now...
        }
      }

      if ( isset( $sf_response["success"] ) && $sf_response["success"] ) {
        $response["success"] = true;
        $response["id"]      = $sf_response["id"];
      } else if ( isset( $sf_response["done"] ) && $sf_response["done"] && count( $sf_response["records"] ) > 0 ) {
        $response["success"] = true;
        $response["id"]      = $sf_response["records"][0]["Id"];
      } else {
        $response = $this->set_response_error_message( $sf_response );
        $response["error_message"] = $response["error_message"] . "||" . $this->debug_string_backtrace();
      }

      return $response;
    }

    /**
     * Return object's ID that has provided values.
     *
     * @param  string  $name
     * @param  array   $values
     * @param  array   $field_types   Salesforce field type by field name.
     * @return array
     */
    private function get_object( string $name, array $values, array $field_types = array() ) {
      $sf_response = $this->get_objects("Id", $name, $values, $field_types);
      $response = array();

      if ( isset( $sf_response["done"] ) && $sf_response["done"] && count( $sf_response["records"] ) > 0 ) {
        $response["success"] = true;
        $response["id"]      = $sf_response["records"][0]["Id"];
      } else {
        $response = $this->set_response_error_message( $sf_response );
        $response["error_message"] = $response["error_message"] . "||" . $this->debug_string_backtrace();
      }
      return $response;
    }

    private function get_objects(string $columns, string $name, array $values, array $field_types = array() ) {
      $query = "SELECT " . $columns . " FROM " . $name . " WHERE ";

      $where_query_part = "";
      foreach ( $values as $key => $val ) {
        // checking for boolean attributes is not needed!
        if ( is_bool( $val ) || $val == "true" || $val == "false" ) {
          continue;
        }

        // field names come from relationship settings; reject anything that
        // is not a plain Salesforce API name
        if ( !preg_match( "/^[A-Za-z0-9_]+$/", (string) $key ) ) {
          continue;
        }

        if ( !empty( $where_query_part ) ) {
          $where_query_part .= " AND ";
        }

        $type = isset( $field_types[ $key ] ) ? $field_types[ $key ] : "";
        $where_query_part .= $key . "=" . $this->soql_value( $val, $type );
      }
      $query .= $where_query_part;

      // $url = $this->instance_url . "/services/data/" . $this->api_version . "/query?q=" . urlencode( $query );
      // $sf_response = $this->get_response( $url );
      $sf_response = $this->run_query($query);
      return $sf_response;
    }

    /**
     * Return the value formatted for a SOQL filter on a field of the given
     * Salesforce type. Numbers and dates go unquoted; everything else,
     * including fields of unknown type, is quoted as a string.
     *
     * @param  mixed   $val
     * @param  string  $type
     * @return string
     */
    private function soql_value( $val, string $type ) {
      if ( in_array( $type, array( "double", "currency", "int", "number", "percent" ), true ) && is_numeric( $val ) ) {
        return (string) ( $val + 0 );
      }
      if ( $type === "date" && preg_match( "/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/", (string) $val ) ) {
        return (string) $val;
      }
      return $this->soql_quote( (string) $val );
    }

    private function run_query($query) {
      $url = $this->instance_url . "/services/data/" . $this->api_version . "/query?q=" . urlencode( $query );
      $sf_response = $this->get_response( $url );

      $error_response = $this->get_error_status( $sf_response );
      if ( $error_response == "solved" ) {
        $response = $this->get_response( $url );
      } 

      return $sf_response;
    }

    /**
     * Extract error message and code from salesforce response to appropriate array
     * @param array $sf_response
     * @return array
     */
    private function set_response_error_message( array $sf_response ) {
      $response["success"] = false;
      if ( !empty( $sf_response[0]["errorCode"] ) && !empty( $sf_response[0]["message"]) ) {
        $response["error_code"]    = $sf_response[0]["errorCode"];
        $response["error_message"] = $sf_response[0]["message"];
      } else {
        $response["error_code"]    = "UNKNOWN";
        $response["error_message"] = "Unknown error occurred. " . str_replace(PHP_EOL, '', print_r($sf_response, true));
      }
      return $response;
    }

    /**
     * Return Standard Price Book's ID
     * @return string
     */
    public function get_standard_price_book_id() {
      $query = "SELECT Id FROM Pricebook2 WHERE IsStandard=true";

      $url = $this->instance_url . "/services/data/" . $this->api_version . "/query?q=" . urlencode( $query );
      $response = $this->get_response( $url );
      $error_response = $this->get_error_status( $response );
      if ( $error_response == "solved" ) {
        $response = $this->get_response( $url );
      } else if ( $error_response == "failed" ) {
        return null;
      }

      if ( $response["done"] ) {
        return $response["records"][0]["Id"];
      } else {
        return null;
      }
    }

    /**
     * Return array of all available Salesforce objects or null in case of failure
     * @return array
     */
    public function get_all_objects() {
      $url = $this->instance_url . "/services/data/" . $this->api_version . "/sobjects/";
      $response = $this->get_response( $url );

      $error_response = $this->get_error_status( $response );
      if ( $error_response == "solved" ) {
        $response = $this->get_response( $url );
      } else if ( $error_response == "failed" ) {
        return null;
      }

      return $response;
    }

    /**
     * Return object description or null in case of failure
     * @param string $object_name
     * @return array
     */
    public function get_object_description( $object_name ) {
      $url = $this->instance_url . "/services/data/" . $this->api_version . "/sobjects/" . $object_name . "/describe/" ;
      $response = $this->get_response( $url );

      $error_response = $this->get_error_status( $response );
      if ( $error_response == "solved" ) {
        $response = $this->get_response( $url );
      } else if ( $error_response == "failed" ) {
        return null;
      }

      return $response;
    }

    /**
     * Call API and returns array of products with unit prices
     * @return array
     */
    private function query_products() {
      $query = "SELECT Product2.Id, Product2.Name, Product2.ProductCode, Product2.Description, "
      . "Product2.isActiveOnlineProduct__c, PricebookEntry.UnitPrice FROM PricebookEntry";

      $url = $this->instance_url . "/services/data/" . $this->api_version . "/query?q=" . urlencode( $query );

      return $this->get_response( $url );
    }

    /**
     * Return array of products with unit prices
     * @return array or null if failed
     */
    public function get_products() {
      $response = $this->query_products();

      $error_response = $this->get_error_status( $response );
      if ( $error_response == "solved" ) {
        $response = $this->query_products();
      } else if ( $error_response == "failed" ) {
        return null;
      }

      try {
        $products = array();
        foreach( $response["records"] as $product ) {
          if ( !$this->is_product_id_in_array( $product["Product2"]["Id"], $products ) ) {
            array_push( $products, array(
              "id"          => trim( $product["Product2"]["Id"] ),
              "name"        => $product["Product2"]["Name"],
              "code"        => $product["Product2"]["ProductCode"],
              "unit_price"  => $product["UnitPrice"],
              "is_active"   => $product["Product2"]["isActiveOnlineProduct__c"],
              "wand_id"     => $product["Product2"]["Product_4D_Wand_ID__c"]
            ) );
          }
        }
        return $products;
      } catch( Exception $e ) {
        return null;
      }
    }

    /**
     * Return true if there is a provided id multidimensional products array
     * @param string 	$product_id
     * @param array 	$products (2D)
     * @return boolean
     */
    private function is_product_id_in_array( $product_id, $products ) {
      foreach( $products as $product ) {
        if ( $product["id"] == $product_id ) {
          return true;
        }
      }
      return false;
    }

    /**
     * Scan API response array for errors and call appropriate handle method if any
     * @param array $response
     * @return string "solved", "failed", "none", "duplicate value"
     */
    private function get_error_status( $response ) {

      if ( empty( $response ) ) {
        return "failed";
      }

      if ( array_key_exists( 0, $response ) && array_key_exists( "errorCode", $response[0] ) ) {
        if ( $response[0]["errorCode"] == "INVALID_SESSION_ID" ) {
          if ( $this->revalidate_token() ) {
            return "solved";
          } else {
            return "failed";
          }
        } else if ( $response[0]["errorCode"] == "DUPLICATE_VALUE" ) {
          return "duplicate value";
        } else if ( $response[0]["errorCode"] == "STANDARD_PRICE_NOT_DEFINED" ) {
          return "no standard price";
        }

        return "failed";
      }

      return "none";
    }

    /**
     * Return the ID of the existing record named in a DUPLICATE_VALUE error,
     * e.g. "duplicate value found: Key__c duplicates value on record with id: a0O...".
     * Salesforce writes "<unknown>" when the user can't see that record.
     * @param array $response
     * @return string - empty if no ID found
     */
    private function get_duplicate_record_id( $response ) {
      if ( empty( $response[0]["message"] ) || !is_string( $response[0]["message"] ) ) {
        return "";
      }
      if ( preg_match( "/record with id: ([A-Za-z0-9]{15}(?:[A-Za-z0-9]{3})?)\\b/", $response[0]["message"], $matches ) ) {
        return $matches[1];
      }
      return "";
    }

    /**
     * Delete all OrderItems connected to an Order with given ID
     * @param string $order_id
     */
     private function delete_orders_items( $order_id ) {
       $query = "SELECT Id FROM OrderItem WHERE OrderId=" . $this->soql_quote( (string) $order_id );

       $url = $this->instance_url . "/services/data/" . $this->api_version . "/query?q=" . urlencode( $query );
       $order_items_response = $this->get_response( $url );
       foreach( $order_items_response["records"] as $order_item ) {
         $url_delete = $this->instance_url . "/services/data/" . $this->api_version . "/sobjects/OrderItem/" . urlencode( $order_item["Id"] );
         $this->get_response( $url_delete, true, "delete" );
       }

    }

    function debug_string_backtrace() {
      ob_start();
      debug_print_backtrace(0,7);
      $trace = ob_get_contents();
      ob_end_clean();

      // replace new lines with ''
      $trace = str_replace('\n', '', $trace);

      // ignore path
      $trace = str_replace(dirname(__FILE__, 4), '', $trace);

      return $trace;
    }
  }
}
