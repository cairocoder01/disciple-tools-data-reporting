<?php


class DT_Data_Reporting_Tools
{
    // limit filtering to only those that are manually implemented for activity
    private static $filter_fields = [ 'tags', 'sources', 'type' ];
    private static $supported_filters = [
        'sort' => true,
        'limit' => true,
        'offset' => true,
        'tags' => true,
        'sources' => true,
        'type' => true,
        'last_modified' => true,
        'date' => true,
        'snapshot_date' => true,
    ];

    private static $excluded_fields = array(
        'contacts' => array( 'name', 'nickname', 'tasks', 'facebook_data' ),
        'default' => array( 'name' ),
    );

    private static function is_excluded_field( $type, $field_key ) {
        if ( array_key_exists( $type, self::$excluded_fields ) ) {
            return in_array( $field_key, self::$excluded_fields[$type] );
        }
        return in_array( $field_key, self::$excluded_fields['default'] );
    }
    /**
     * With a Mapbox key the theme hides location_grid and shows location_grid_meta instead.
     * location_grid is still populated (every grid meta entry also adds its grid ID there),
     * so keep exporting it, reduced to country/admin1.
     */
    private static function is_hidden_for_mapbox( $field ) {
        return ( $field['type'] ?? '' ) === 'location' && !empty( $field['mapbox'] );
    }

    /**
     * Whether a field is included in record and snapshot exports
     * @param string $post_type
     * @param string $field_key
     * @param array $field
     * @return bool
     */
    private static $non_exported_field_types = [ 'communication_channel', 'location_meta', 'image', 'file_upload' ];

    private static function is_exported_field( $post_type, $field_key, $field ) {
        // communication channels are PII, location_meta holds coordinates and geocoded addresses,
        // and image/file_upload values are photos, file names and signed storage URLs
        if ( in_array( $field['type'] ?? '', self::$non_exported_field_types, true ) ) {
            return false;
        }
        if ( self::is_excluded_field( $post_type, $field_key ) ) {
            return false;
        }
        if ( !empty( $field['hidden'] ) && !self::is_included_hidden_field( $post_type, $field_key ) && !self::is_hidden_for_mapbox( $field ) ) {
            return false;
        }
        return true;
    }

    private static $included_hidden_fields = array(
        'contacts' => array( 'accepted', 'source_details', 'type' ),
        'default' => array( 'type' )
    );
    private static function is_included_hidden_field( $type, $field_key ) {
        if ( array_key_exists( $type, self::$included_hidden_fields ) ) {
            return in_array( $field_key, self::$included_hidden_fields[$type] );
        }
        return in_array( $field_key, self::$included_hidden_fields['default'] );
    }

    /**
     * Fetch data by type
     * @param $data_type contacts|contact_activity|contact_snapshots|{post_type}|{post_type_singular}_activity
     * @param $config_key
     * @param bool $flatten
     * @param null $limit
     * @return array Columns, rows, and total count
     */
    public static function get_data( string $data_type, $config_key, $flatten = false, $limit = null, $offset = null ) {
        $config = self::get_config_by_key( $config_key );
        $config_progress = self::get_config_progress_by_key( $config_key );

        // Get the settings for this data type from the config
        $type_configs = isset( $config['data_types'] ) ? $config['data_types'] : [];
        $type_config = isset( $type_configs[$data_type] ) ? $type_configs[$data_type] : [];
        $last_exported_value = isset( $config_progress[$data_type] ) ? $config_progress[$data_type] : null;
        $all_data = !isset( $type_config['all_data'] ) || boolval( $type_config['all_data'] );
        // Use limit from config only if all_data is false
        $limit = $limit ?? ( !$all_data && isset( $type_config['limit'] ) ? intval( $type_config['limit'] ) : 100 );
        // dt_write_log(json_encode($type_config));

        // for activity types, convert `contact_activity` to `contacts` to get correct filter
        $root_type = str_replace( '_activity', 's', $data_type );
        $root_type = str_replace( '_snapshots', 's', $root_type );
        $is_activity = str_contains( $data_type, '_activity' );
        $is_snapshots = str_contains( $data_type, '_snapshots' );
        $filter_key = $root_type . '_filter';
        $filter = $config && isset( $config[$filter_key] ) ? $config[$filter_key] : [];

        if ( !$all_data ) {
            if ( $limit ) {
                $filter['limit'] = $limit;
            }
            if ( $offset ) {
                $filter['offset'] = $offset;
            }
        }

        // If not exporting everything, add limit and filter for last value
        if ( !$all_data && !empty( $last_exported_value ) ) {
            $date_field = $is_activity ? 'date' : 'last_modified';
            if ( $is_activity ) {
                $date_field = 'date';
            } else if ( $is_snapshots ) {
                $date_field = 'snapshot_date';
            }
            $filter[$date_field] = [
                'start' => $last_exported_value,
            ];
        }
        // dt_write_log( 'Filters: ' . json_encode( $filter ) );
        // Fetch the data
        $result = null;
        if ( $is_activity ) {
            $result = self::get_post_activity( $root_type, $filter );
        } else if ( $is_snapshots ) {
            $result = self::get_post_snapshots( $root_type, $flatten, $filter );
        } else {
            $result = self::get_posts( $data_type, $flatten, $filter );
        }

        return $result;
    }

    public static function get_post_snapshots( $post_type, $flatten = false, $filter = null ) {
        $filter = $filter ? array_intersect_key( $filter, self::$supported_filters ) : array();

        // Fetch all post data
        try {
            $snapshots = self::query_post_snapshots( $post_type, $filter );
            dt_write_log( sizeof( $snapshots['snapshots'] ) . ' of ' . $snapshots['total'] . " - $post_type snapshots" );
        } catch ( Exception $ex ) {
            dt_write_log( "Error fetching $post_type snapshots: {$ex->getMessage()}" );
            return array( null, null, 0 );
        }

        $items = array();

        $post_settings = apply_filters( 'dt_get_post_type_settings', array(), $post_type );
        $fields = $post_settings['fields'];
        $base_url = self::get_current_site_base_url();
        $locations = self::get_location_data( $snapshots['posts'] );

        // process each post
        foreach ( $snapshots['snapshots'] as $index => $snapshot ) {
            $result = $snapshot['post_content'];
//      dt_write_log( json_encode( $result ) );
            $post = array(
            'ID' => $result['ID'],
            'Created' => null,
            );

            if ( isset( $result['post_date'] ) && !empty( $result['post_date'] ) && is_numeric( $result['post_date'] ) ) {
                $post['Created'] = gmdate( 'Y-m-d H:i:s', $result['post_date'] );
            }

          // Loop over all fields to parse/format each
            foreach ( $fields as $field_key => $field ){
                if ( !self::is_exported_field( $post_type, $field_key, $field ) ) {
                    continue;
                }

                $type = $field['type'];

                $field_value = self::get_snapshot_field_value( $result, $field_key, $type, $flatten, $fields, $locations );

              /*if ( $post_type === 'contacts' ) {
              // if we calculated the baptism generation, set it here
              if ( $field_key == 'baptism_generation' && isset( $contact_generations[$result['ID']] ) ) {
              if ( $fields[$field_key]['type'] === 'number' ) {
              $generation = $contact_generations[$result['ID']];
              $field_value = empty( $generation ) ? '' : intval( $generation );
              } else {
              $field_value = $contact_generations[$result['ID']];
              }
              }
              }*/

                $field_value = apply_filters( 'dt_data_reporting_field_output', $field_value, $type, $field_key, $flatten );
                $post[$field_key] = $field_value;
            }
            $post['site'] = $base_url;

            $post['period'] = $snapshot['period'];
            $post['period_interval'] = $snapshot['period_interval'];
            $post['period_start'] = $snapshot['period_start'];
            $post['period_end'] = $snapshot['period_end'];
            $post['snapshot_date'] = $snapshot['snapshot_date'];
//      dt_write_log( json_encode( $post ) );
            $items[] = $post;
        }
        $columns = self::build_columns( $fields, $post_type );
        array_push($columns, array(
            'key' => 'period',
            'name' => 'Period',
            'type' => 'text',
            'bq_type' => 'STRING',
            'bq_mode' => 'NULLABLE',
            ), array(
            'key' => 'period_interval',
            'name' => 'Interval',
            'type' => 'text',
            'bq_type' => 'STRING',
            'bq_mode' => 'NULLABLE',
            ), array(
            'key' => 'period_start',
            'name' => 'Period Start',
            'type' => 'date',
            'bq_type' => 'TIMESTAMP',
            'bq_mode' => 'NULLABLE',
            ), array(
            'key' => 'period_end',
            'name' => 'Period End',
            'type' => 'date',
            'bq_type' => 'TIMESTAMP',
            'bq_mode' => 'NULLABLE',
            ), array(
            'key' => 'snapshot_date',
            'name' => 'Snapshot Date',
            'type' => 'date',
            'bq_type' => 'TIMESTAMP',
            'bq_mode' => 'NULLABLE',
        ));
        return array( $columns, $items, $snapshots['total'] );
    }

    /**
     * Fetch post activity
     * @param string $post_type
     * @param null $filter
     * @return array Columns, rows, and total count
     */
    public static function get_post_activity( $post_type, $filter = null ) {
        $filter = $filter ? array_intersect_key( $filter, self::$supported_filters ) : array();

        $activities = self::query_post_activity( $post_type, $filter );
        dt_write_log( sizeof( $activities['activity'] ) . ' of ' . $activities['total'] . " - $post_type activity" );
        $items = array();

        $base_url = self::get_current_site_base_url();

        foreach ( $activities['activity'] as $index => $result ) {
            $activity = $result;
            $activity['site'] = $base_url;

            $items[] = $activity;
        }

        $columns = array(
            array(
                'key' => 'id',
                'name' => 'ID',
                'type' => 'string',
                'bq_type' => 'STRING',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'meta_id',
                'name' => 'Meta ID',
                'type' => 'number',
                'bq_type' => 'INTEGER',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'post_id',
                'name' => 'Post ID',
                'type' => 'number',
                'bq_type' => 'INTEGER',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'user_id',
                'name' => 'User ID',
                'type' => 'number',
                'bq_type' => 'INTEGER',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'user_name',
                'name' => 'User',
                'type' => 'string',
                'bq_type' => 'STRING',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'action_type',
                'name' => 'Action Type',
                'type' => 'string',
                'bq_type' => 'STRING',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'action_field',
                'name' => 'Action Field',
                'type' => 'string',
                'bq_type' => 'STRING',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'action_value',
                'name' => 'Action Value',
                'type' => 'string',
                'bq_type' => 'STRING',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'action_value_friendly',
                'name' => 'Action Value (Friendly)',
                'type' => 'string',
                'bq_type' => 'STRING',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'action_value_order',
                'name' => 'Action Value Order',
                'type' => 'number',
                'bq_type' => 'INTEGER',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'action_old_value',
                'name' => 'Action Old Value',
                'type' => 'string',
                'bq_type' => 'STRING',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'note',
                'name' => 'Note',
                'type' => 'string',
                'bq_type' => 'STRING',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'date',
                'name' => 'Date',
                'type' => 'date',
                'bq_type' => 'TIMESTAMP',
                'bq_mode' => 'NULLABLE',
            ),
            array(
                'key' => 'site',
                'name' => 'Site',
                'type' => 'string',
                'bq_type' => 'STRING',
                'bq_mode' => 'NULLABLE',
            ),
        );

        return array( $columns, $items, $activities['total'] );
    }

    /**
     * Fetch post data to return
     * @param string $post_type
     * @param bool $flatten
     * @param null $filter
     * @return array Columns, rows, and total count
     */
    public static function get_posts( $post_type, $flatten = false, $filter = null ) {
        $is_dt_1_0 = version_compare( wp_get_theme()->version, '1.0.0', '>=' );

      // Fetch all post data
        try {
            $posts = self::query_posts( $post_type, $filter );
            dt_write_log( sizeof( $posts['posts'] ) . ' of ' . $posts['total'] . " - $post_type" );
        } catch ( Exception $ex ) {
            dt_write_log( "Error fetching $post_type: {$ex->getMessage()}" );
            return array( null, null, 0 );
        }

        $contact_generations = array();
        if ( $post_type === 'contacts' ) {
          // Build contact generations
          // taken from [dt-theme]/dt-metrics/counters/counter-baptism.php::save_all_contact_generations
            $raw_baptism_generation_list = Disciple_Tools_Counter_Baptism::query_get_all_baptism_connections();
            $all_baptisms = Disciple_Tools_Counter_Baptism::build_baptism_generation_counts( $raw_baptism_generation_list );
            foreach ( $all_baptisms as $baptism_generation ) {
                $generation = $baptism_generation['generation'];
                $baptisms = $baptism_generation['ids'];
                foreach ( $baptisms as $contact ) {
                    $contact_generations[$contact] = $generation;
                }
            }
        }

        $items = array();

        $post_settings = apply_filters( 'dt_get_post_type_settings', array(), $post_type );
        $fields = $post_settings['fields'];
        $base_url = self::get_current_site_base_url();
        $locations = self::get_location_data( $posts['posts'] );

      // process each post
        foreach ( $posts['posts'] as $index => $result ) {
            $post = array(
            'ID' => $result['ID'],
            'Created' => $result['post_date'],
            );

          // Theme v1.0.0 changes post_date to a proper date object we need to format
            if ( $is_dt_1_0 && isset( $result['post_date']['timestamp'] ) ) {
                $post['Created'] = !empty( $result['post_date']['timestamp'] ) && is_numeric( $result['post_date']['timestamp'] ) ? gmdate( 'Y-m-d H:i:s', $result['post_date']['timestamp'] ) : '';
            }

          // Loop over all fields to parse/format each
            foreach ( $fields as $field_key => $field ){
                if ( !self::is_exported_field( $post_type, $field_key, $field ) ) {
                    continue;
                }

                $type = $field['type'];

                $field_value = self::get_field_value( $result, $field_key, $type, $flatten, $locations );


                if ( $post_type === 'contacts' ) {
                  // if we calculated the baptism generation, set it here
                    if ( $field_key == 'baptism_generation' && isset( $contact_generations[$result['ID']] ) ) {
                        if ( $fields[$field_key]['type'] === 'number' ) {
                            $generation = $contact_generations[$result['ID']];
                            $field_value = empty( $generation ) ? '' : intval( $generation );
                        } else {
                            $field_value = $contact_generations[$result['ID']];
                        }
                    }
                }

                $field_value = apply_filters( 'dt_data_reporting_field_output', $field_value, $type, $field_key, $flatten );
                $post[$field_key] = $field_value;
            }
            $post['site'] = $base_url;

            $items[] = $post;
        }
        $columns = self::build_columns( $fields, $post_type );
        return array( $columns, $items, $posts['total'] );
    }

    /**
     * Fetch post data by type
     * @param $post_type
     * @param null $filter
     * @return array|WP_Error
     * @throws Exception If DT_Posts::list_posts throws an error.
     */
    private static function query_posts( $post_type, $filter = null ) {
        // limit filtering to only those that are manually implemented for activity
        $filter = $filter ? array_intersect_key( $filter, self::$supported_filters ) : array();

        // By default, sort by last updated date
        if ( !isset( $filter['sort'] ) ) {
            $filter['sort'] = 'last_modified';
        }

        // Personal contacts are private to their owner and never exported
        if ( $post_type === 'contacts' ) {
            $filter['type'] = array_merge( $filter['type'] ?? [], [ '-personal' ] );
        }

        $posts = DT_Posts::list_posts( $post_type, $filter, false );
        if ( is_wp_error( $posts ) ) {
            $error_message = $posts->get_error_message() ?? '';
            throw new Exception( $error_message );
        }

        if ( !isset( $filter['limit'] ) ) {
            // if total is greater than length, recursively get more
            $retrieved_posts = sizeof( $posts['posts'] );
            while ( $retrieved_posts < $posts['total'] ) {
                $filter['offset'] = sizeof( $posts['posts'] );
                $next_posts = DT_Posts::list_posts( $post_type, $filter, false );
                if ( is_wp_error( $next_posts ) ) {
                    $error_message = $next_posts->get_error_message() ?? '';
                    throw new Exception( $error_message );
                }
                $posts['posts'] = array_merge( $posts['posts'], $next_posts['posts'] );
                dt_write_log( 'adding ' . sizeof( $next_posts['posts'] ) );
                $retrieved_posts = sizeof( $posts['posts'] );
                dt_write_log( $retrieved_posts . ' of ' . $posts['total'] );
            }
        }

        return $posts;
    }

    private static function query_post_activity( $post_type, $filter ) {
        global $wpdb;

        // By default, sort by last updated date
        if ( !isset( $filter['sort'] ) ) {
            $filter['sort'] = 'last_modified';
        }

        $post_settings = apply_filters( 'dt_get_post_type_settings', array(), $post_type );
        $fields = $post_settings['fields'];
        $excluded_fields = array_key_exists( $post_type, self::$excluded_fields )
          ? self::$excluded_fields[$post_type]
          : self::$excluded_fields['default'];
        // `title` is a legacy key some sites log name changes under
        $hidden_fields = array_merge( array( 'duplicate_of', 'title' ), $excluded_fields );

        $channel_keys = array();
        $location_keys = array();
        $file_keys = array();
        foreach ( $fields as $field_key => $field ){
            if ( in_array( $field['type'] ?? '', [ 'image', 'file_upload' ], true ) ) {
                $file_keys[] = $field_key;
            }
            if ( ( $field['type'] ?? '' ) === 'communication_channel' ) {
                $channel_keys[] = $field_key;
            }
            if ( ( $field['type'] ?? '' ) === 'location' ) {
                $location_keys[] = $field_key;
            }
        }

        foreach ( $fields as $field_key => $field ){
            // location_meta activity carries the geocoded address; the matching location_grid row records the same change
            if ( ( $field['type'] ?? '' ) === 'location_meta' ) {
                $hidden_fields[] = $field_key;
                continue;
            }
            if ( isset( $field['hidden'] ) && $field['hidden'] === true ){
                // if field is marked as exception to hidden fields, don't exclude it here
                if ( self::is_included_hidden_field( $post_type, $field_key ) || self::is_hidden_for_mapbox( $field ) ) {
                    continue;
                }
                $hidden_fields[] = $field_key;
            }
        }
        $hidden_keys = dt_array_to_sql( $hidden_fields );
        // phpcs:disable
        // WordPress.WP.PreparedSQL.NotPrepared

        // Subquery to filter by posts associated with the activity
        $post_filter_subquery = "SELECT
            DISTINCT post_id
            FROM `$wpdb->postmeta`
            WHERE 1=1
            AND post_id NOT IN ( SELECT post_id FROM `$wpdb->postmeta` WHERE meta_key = 'type' AND meta_value = 'personal' ) ";
        foreach( self::$filter_fields as $filter_key ) {
            if ( in_array($filter_key, ['sort', 'limit', 'offset']) ) {
                continue;
            }
            if (isset($filter[$filter_key])) {
                $post_filter_subquery .= "AND (meta_key='" . esc_sql($filter_key) . "' and meta_value in (" . dt_array_to_sql($filter[$filter_key]) . ")) ";
            }
        }

//        $charset = $wpdb->get_charset_collate();
        $charset = $wpdb->collate;
        $collate = !empty($charset) ? "COLLATE $charset" : "";

        // Query dt_activity_log table
        $query_activity_select = "SELECT
                CONCAT('A', histid) as id,
                meta_id,
                object_id,
                user_id,
                user_caps $collate as user_caps,
                action $collate as action,
                meta_key $collate as meta_key,
                meta_value $collate as meta_value,
                old_value $collate as old_value,
                object_type $collate as object_type,
                object_subtype $collate as object_subtype,
                field_type $collate as field_type,
                object_note $collate as object_note,
                FROM_UNIXTIME(hist_time) AS date ";
        $query_activity_from = "FROM `$wpdb->dt_activity_log` ";
        $query_activity_where = "
            WHERE `object_type` = %s
                 AND meta_key NOT IN ( $hidden_keys )
                 AND meta_key NOT LIKE '%%\\_magic\\_key'
                 AND ( field_type IS NULL OR field_type <> 'hash' )
                 AND object_id IN ( $post_filter_subquery ) ";

        // Query wp_comments table
        $query_comments_select = "SELECT CONCAT('C', comment_ID) as id,
                comment_ID as meta_id,
                comment_post_ID as object_id,
                user_id,
                comment_author as user_caps,
                comment_type as action,
                NULL as meta_key,
                NULL as meta_value,
                NULL as old_value,
                post_type as object_type,
                NULL as object_subtype,
                NULL as field_type,
                comment_content as object_note,
                comment_date_gmt as date ";
        $query_comments_from = "FROM `$wpdb->comments` c
            LEFT JOIN `$wpdb->posts` p on c.comment_post_ID=p.ID ";
        $query_comments_where = "
            WHERE comment_type not in ('comment', 'duplicate')
                AND p.post_type=%s
                AND comment_post_ID IN ( $post_filter_subquery ) ";

        // If there is a last date value, find activity new than that
        if ( isset($filter['date']) && isset($filter['date']['start']) ) {
            $start = $filter['date']['start'];
            $since = strtotime($start);

            $query_activity_where .= "AND hist_time >= " . esc_sql( $since ) . " ";
            $query_comments_where .= "AND comment_date_gmt >= '" . esc_sql( $start ) . "' ";
        }

        // Set UTC as time zone for subsequent queries
        $wpdb->query("SET time_zone='+00:00';");

        // Join 2 queries in a union
        $query = "
            $query_activity_select
            $query_activity_from
            $query_activity_where
            UNION
            $query_comments_select
            $query_comments_from
            $query_comments_where
            ORDER BY date ASC ";
        $params = array($post_type, $post_type);

        $total_activities = $wpdb->get_var($wpdb->prepare(
          "SELECT count(*) from ($query) as temp",
          $params
        ));
        if (isset($filter['limit'])) {
            $query .= "LIMIT %d ";
            $params[] = $filter['limit'];
        }
        if (isset($filter['offset'])) {
          $query .= "OFFSET %d ";
          $params[] = $filter['offset'];
        }
        $prepared_sql = $wpdb->prepare(
            $query,
            $params
        );
        //dt_write_log($prepared_sql);
        $activity = $wpdb->get_results($prepared_sql);

        //@phpcs:enable

        // Location activity holds the exact grid ID (often city level); look up each one's admin1/country
        $location_grid_ids = array();
        foreach ( $activity as $a ) {
            if ( in_array( $a->meta_key, $location_keys, true ) ) {
                $location_grid_ids[] = $a->meta_value;
                $location_grid_ids[] = $a->old_value;
            }
        }
        $admin1_locations = self::get_admin1_locations( $location_grid_ids );

        $activity_simple = array();
        foreach ( $activity as $a ) {
            $a->object_note = DT_Posts::format_activity_message( $a, $post_settings );

            $value_friendly = $a->meta_value;
            $value_order = 0;
            if ( isset( $fields[$a->meta_key] ) ) {
                switch ( $fields[$a->meta_key]['type'] ) {
                    case 'key_select':
                    case 'multi_select':
                    case 'tags':
                        $field_options = $fields[$a->meta_key]['default'] ?? [];
                        if ( !is_array( $field_options ) ) {
                            $field_options = [];
                        }
                        $keys = array_keys( $field_options );
                        $value_friendly = $field_options[$a->meta_value]['label'] ?? $a->meta_value;
                        $key_index = array_search( $a->meta_value, $keys );
                        $value_order = ( $key_index === false ) ? 0 : $key_index + 1;
                        break;
                    default:
                        break;
                }
            }
            $action_value = $a->meta_value;
            $action_old_value = $a->old_value;
            $channel_key = self::get_activity_channel_key( $a, $channel_keys, $fields );
            if ( $channel_key !== null ) {
                // Communication channel values are PII: keep the event, drop the values
                $action_value = '';
                $action_old_value = '';
                $value_friendly = '';
                $a->object_note = self::format_channel_activity_note( $a, $fields[$channel_key]['name'] ?? $channel_key );
            } else if ( in_array( $a->meta_key, $file_keys, true ) || in_array( $a->field_type, [ 'image', 'file_upload' ], true ) ) {
                // Storage keys, file names and the theme's "Uploaded file: name.jpg" note
                $action_value = '';
                $action_old_value = '';
                $value_friendly = '';
                /* translators: %s: field label, e.g. Picture */
                $a->object_note = sprintf( __( '%s updated', 'disciple-tools-data-reporting' ), $fields[$a->meta_key]['name'] ?? $a->meta_key );
            } else if ( in_array( $a->meta_key, $location_keys, true ) ) {
                // Reduce to admin1/country like record exports do
                $deleted = $a->meta_value === 'value_deleted';
                $location = $admin1_locations[$deleted ? $a->old_value : $a->meta_value] ?? null;
                $action_value = $deleted ? 'value_deleted' : ( $location['grid_id'] ?? '' );
                $action_old_value = $admin1_locations[$a->old_value]['grid_id'] ?? '';
                $value_friendly = $location['label'] ?? '';
                $a->object_note = self::format_location_activity_note( $deleted, $value_friendly, $fields[$a->meta_key]['name'] ?? $a->meta_key );
            } else if ( $a->field_type === 'connection' || $a->object_subtype === 'p2p' ) {
                // The theme's connection note names the connected record; meta_value already holds its ID
                $a->object_note = self::format_connection_activity_note( $a, $fields );
            } else if ( str_starts_with( (string) $a->id, 'C' ) ) {
                /**
                 * Comment rows (conversation tabs, update-needed notices, plugin comment types) hold
                 * free text and author names. Export only the event unless a site opts in per type.
                 *
                 * @param bool   $include      Whether to export the comment's content and author. Default false.
                 * @param string $comment_type The comment type, e.g. facebook, updated_needed.
                 * @param string $post_type    The post type being exported.
                 */
                if ( !apply_filters( 'dt_data_reporting_export_comment_content', false, $a->action, $post_type ) ) {
                    $a->object_note = '';
                    $a->user_caps = '';
                }
            }

            // Site-link activity stores the link's ID in user_caps, or its secret site key in older rows; export the link title instead
            $user_name = $a->user_caps;
            if ( is_string( $user_name ) && preg_match( '/^site_link:(\d+)$/', $user_name, $matches ) ) {
                $site_link_id = (int) $matches[1];
                $user_name = get_post_type( $site_link_id ) === 'site_link_system' ? get_the_title( $site_link_id ) : '';
            } else if ( is_string( $user_name ) && strlen( $user_name ) === 32 && ctype_xdigit( $user_name ) ) {
                $site_link_id = class_exists( 'Site_Link_System' ) ? Site_Link_System::get_post_id_by_site_key( $user_name ) : false;
                $user_name = $site_link_id ? get_the_title( $site_link_id ) : '';
            }
            $activity_simple[] = array(
                'id' => $a->id,
                'meta_id' => $a->meta_id,
                'post_id' => $a->object_id,
                'user_id' => $a->user_id,
                'user_name' => $user_name,
                'action_type' => $a->action,
                'action_field' => $a->meta_key,
                'action_value' => $action_value,
                'action_value_friendly' => $value_friendly,
                'action_value_order' => $value_order,
                'action_old_value' => $action_old_value,
                'note' => $a->object_note,
                'date' => $a->date,
            );
        }

        return array(
            'activity' => $activity_simple,
            'total' => $total_activities
        );
    }

    /**
     * Communication channel activity is logged under suffixed meta keys (e.g. contact_phone_1a2,
     * contact_phone_1a2_details), and older rows can have an empty field_type, so match on the
     * channel field key prefix as well as field_type.
     * @return string|null The channel field key, or null if this is not channel activity
     */
    private static function get_activity_channel_key( $activity, array $channel_keys, array $fields ) {
        $meta_key = (string) ( $activity->meta_key ?? '' );
        if ( $meta_key === '' ) {
            return null;
        }
        foreach ( $channel_keys as $channel_key ) {
            if ( $meta_key === $channel_key || str_starts_with( $meta_key, $channel_key . '_' ) ) {
                return $channel_key;
            }
        }
        // Same fallback the theme uses when formatting: unknown contact_* keys are channels
        if ( ( $activity->field_type ?? '' ) === 'communication_channel'
            || ( str_starts_with( $meta_key, 'contact_' ) && !isset( $fields[$meta_key] ) ) ) {
            $parts = explode( '_', $meta_key );
            return $parts[0] . '_' . ( $parts[1] ?? '' );
        }
        return null;
    }

    private static function format_channel_activity_note( $activity, $label ) {
        if ( str_ends_with( (string) $activity->meta_key, '_details' ) ) {
            /* translators: %s: communication channel label, e.g. Phone */
            return sprintf( __( '%s details updated', 'disciple-tools-data-reporting' ), $label );
        }
        if ( $activity->meta_value === 'value_deleted' ) {
            /* translators: %s: communication channel label, e.g. Phone */
            return sprintf( __( '%s removed', 'disciple-tools-data-reporting' ), $label );
        }
        if ( empty( $activity->old_value ) ) {
            /* translators: %s: communication channel label, e.g. Phone */
            return sprintf( __( '%s added', 'disciple-tools-data-reporting' ), $label );
        }
        /* translators: %s: communication channel label, e.g. Phone */
        return sprintf( __( '%s updated', 'disciple-tools-data-reporting' ), $label );
    }

    /**
     * Maps location grid IDs to their admin1 (or country, when there is no admin1) location
     * @param array $grid_ids
     * @return array grid_id => [ 'grid_id' => admin1/country grid ID, 'label' => "{country_code}-{admin1 name}" or "{country_code}" ]
     */
    private static function get_admin1_locations( array $grid_ids ) {
        global $wpdb;
        $grid_ids = array_values( array_unique( array_filter( $grid_ids, 'is_numeric' ) ) );
        if ( empty( $grid_ids ) ) {
            return array();
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $wpdb->get_results( $wpdb->prepare( "
            SELECT orig.grid_id, orig.country_code, orig.admin0_grid_id, orig.admin1_grid_id, a1.name AS admin1_name
            FROM $wpdb->dt_location_grid orig
            LEFT JOIN $wpdb->dt_location_grid a1 ON orig.admin1_grid_id = a1.grid_id
            WHERE orig.grid_id IN (" . implode( ',', array_fill( 0, count( $grid_ids ), '%d' ) ) . ')',
            $grid_ids
        ), ARRAY_A );
        // phpcs:enable

        $locations = array();
        foreach ( $rows as $row ) {
            // Nothing below country level, and nothing without a country (e.g. World)
            if ( empty( $row['country_code'] ) ) {
                continue;
            }
            $has_admin1 = !empty( $row['admin1_grid_id'] ) && !empty( $row['admin1_name'] );
            $locations[$row['grid_id']] = array(
                'grid_id' => $has_admin1 ? $row['admin1_grid_id'] : $row['admin0_grid_id'],
                'label' => $has_admin1 ? $row['country_code'] . '-' . $row['admin1_name'] : $row['country_code'],
            );
        }
        return $locations;
    }

    private static function format_location_activity_note( $deleted, $label, $field_label ) {
        if ( $label === '' ) {
            /* translators: %s: location field label, e.g. Locations */
            return sprintf( __( '%s updated', 'disciple-tools-data-reporting' ), $field_label );
        }
        if ( $deleted ) {
            /* translators: 1: country code and state/province, e.g. US-New Jersey, 2: location field label, e.g. Locations */
            return sprintf( __( '%1$s removed from %2$s', 'disciple-tools-data-reporting' ), $label, $field_label );
        }
        /* translators: 1: country code and state/province, e.g. US-New Jersey, 2: location field label, e.g. Locations */
        return sprintf( __( '%1$s added to %2$s', 'disciple-tools-data-reporting' ), $label, $field_label );
    }

    private static function format_connection_activity_note( $activity, array $fields ) {
        // object_subtype holds this post type's connection field key
        $label = $fields[$activity->object_subtype]['name'] ?? $activity->meta_key;
        if ( $activity->action === 'connected to' ) {
            /* translators: 1: connection field label, e.g. Coached by, 2: connected record ID */
            return sprintf( __( '%1$s: added #%2$s', 'disciple-tools-data-reporting' ), $label, $activity->meta_value );
        }
        /* translators: 1: connection field label, e.g. Coached by, 2: connected record ID */
        return sprintf( __( '%1$s: removed #%2$s', 'disciple-tools-data-reporting' ), $label, $activity->meta_value );
    }

    private static function query_post_snapshots( $post_type, $filter ) {
        global $wpdb;

      // By default, sort by snapshot_date (date of snapshot generation)
        if ( !isset( $filter['sort'] ) ) {
            $filter['sort'] = 'snapshot_date';
        }

      // Set UTC as time zone for subsequent queries
        $wpdb->query( "SET time_zone='+00:00';" );

        $table = $wpdb->prefix . 'dt_post_snapshots';
        $where = "WHERE s.post_type=%s AND s.post_id NOT IN ( SELECT post_id FROM `$wpdb->postmeta` WHERE meta_key = 'type' AND meta_value = 'personal' )";
        $params = [ $post_type ];
        if ( isset( $filter['snapshot_date'] ) && isset( $filter['snapshot_date']['start'] ) ) {
            $start = $filter['snapshot_date']['start'];
            $since = strtotime( $start );

            $where .= ' AND s.snapshot_date >= %s';
            $params[] = $filter['snapshot_date']['start'] ?? '2000-01-01 00:00:00';
        }
        foreach ( self::$filter_fields as $filter_key ) {
            if ( isset( $filter[$filter_key] ) && is_array( $filter[$filter_key] ) ) {
                $where .= " AND s.post_id IN ( SELECT post_id FROM `$wpdb->postmeta` WHERE meta_key = %s AND meta_value IN ( " . dt_array_to_sql( $filter[$filter_key] ) . ' ) )';
                $params[] = $filter_key;
            }
        }
        $query = "SELECT s.*
        FROM `$table` as s
        $where
        ORDER BY s.snapshot_date ASC
        ";

        $temp_query = "SELECT count(*) from ($query) as temp";
        $total = $wpdb->get_var($wpdb->prepare(
            $temp_query, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $params
        ));
        if ( isset( $filter['limit'] ) ) {
            $query .= 'LIMIT %d ';
            $params[] = $filter['limit'];
        }
        if ( isset( $filter['offset'] ) ) {
            $query .= 'OFFSET %d ';
            $params[] = $filter['offset'];
        }
        $snapshots = $wpdb->get_results( $wpdb->prepare(
            $query,  // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $params
        ), ARRAY_A );

        $posts = [];
        foreach ( $snapshots as &$snapshot ) {
            if ( isset( $snapshot['post_content'] ) ) {
                $snapshot['post_content'] = json_decode( $snapshot['post_content'], true );
                $posts[] = $snapshot['post_content'];
            } else {
                $snapshot['post_content'] = [];
            }
        }

        return array(
        'snapshots' => $snapshots,
        'posts' => $posts,
        'total' => $total,
        );
    }

    private static function get_label( $result, $key ) {
        return ( array_key_exists( $key, $result ) && is_array( $result[$key] ) && array_key_exists( 'label', $result[$key] ) ) ? $result[$key]['label'] : '';
    }

    /**
     * Fetch location grid data to get country code and admin level 1 for each
     * so we can filter out any more detailed data
     * @param $posts
     * @return mixed
     */
    private static function get_location_data( $posts ) {
        global $wpdb;

        // get all of the location IDs from each post's location_grid field
        $grid_ids = array_reduce( $posts, function ( $ids, $post ) {
            if ( isset( $post['location_grid'] ) ) {
                $location_ids = array_map(function ( $location ) {
                    if ( isset( $location['id'] ) ) {
                        return $location['id'];
                    }
                    return $location;
                }, $post['location_grid']);
                $ids = array_merge( $ids, $location_ids );
            }
            return $ids;
        }, []);

        // return empty if no posts have location data
        if ( count( $grid_ids ) == 0 ) {
            return array();
        }

        // Query to get country_code and admin1 name for each location
        $locations = $wpdb->get_results( $wpdb->prepare("
            select orig.grid_id, orig.country_code, orig.name, a1.name as admin1_name
            from $wpdb->dt_location_grid orig
            left join $wpdb->dt_location_grid a1 on orig.admin1_grid_id=a1.grid_id
            where orig.grid_id in (" .
            implode( ',', array_fill( 0, count( $grid_ids ), '%d' ) ) .
            ')',
            $grid_ids
        ), ARRAY_A );

        // index results by grid_id for easy access without searching
        return array_reduce( $locations, function ( $map, $location ) {
            $map[$location['grid_id']] = $location;
            return $map;
        }, []);
    }

    /**
     * Get field value from result, taking in to account the field type
     * @param $result
     * @param $field_key
     * @param $type
     * @param $flatten
     * @return array|false|int|mixed|string
     */
    private static function get_field_value( $result, $field_key, $type, $flatten, $locations ) {
        if ( key_exists( $field_key, $result ) ) {
            switch ( $type ) {
                case 'key_select':
                    $field_value = self::get_label( $result, $field_key );
                    break;
                case 'multi_select':
                case 'tags':
                    $field_value = $flatten ? implode( ',', $result[$field_key] ) : $result[$field_key];
                    break;
                case 'user_select':
                    $field_value = $result[$field_key]['id'];
                    break;
                case 'date':
                    $field_value = !empty( $result[$field_key]['timestamp'] ) && is_numeric( $result[$field_key]['timestamp'] ) ? gmdate( 'Y-m-d H:i:s', $result[$field_key]['timestamp'] ) : '';
                break;
                case 'location':
                    // Map country and admin1 data from location_grid table to restrict
                    // location to only admin level 1 (first level within a country, like states/provinces)
                    $location_names = array_map( function ( $location ) use ( $locations ) {
                        if ( isset( $locations[$location['id']] ) ) {
                            $grid_loc = $locations[$location['id']];
                            // Try to return "{2-letter-country-code}-{admin1-name}"
                            if ( !empty( $grid_loc['admin1_name'] ) ) {
                                return $grid_loc['country_code'] . '-' . $grid_loc['admin1_name'];
                            }
                            // fall back to just country code
                            return $grid_loc['country_code'];
                        }
                        // if no grid data, return null for safety of not exposing PII
                        return null;
                    }, $result[$field_key] );

                    // Remove null and duplicates
                    $location_names = array_unique( array_filter( $location_names ) );

                    $field_value = $flatten ? implode( ',', $location_names ) : $location_names;
                    break;
                case 'connection':
                    $connection_ids = array_map( function ( $connection ) { return $connection['ID'];
                    }, $result[$field_key] );
                    $field_value = $flatten ? implode( ',', $connection_ids ) : $connection_ids;
                    break;
                case 'number':
                    $field_value = empty( $result[$field_key] ) ? '' : intval( $result[$field_key] );
                    break;
                default:
                    $field_value = $result[$field_key];
                    if ( is_array( $field_value ) ) {
                        $field_value = json_encode( $field_value );
                    }
                    break;
            }
        } else {
            // Set default/blank value
            switch ( $type ) {
                case 'number':
                    $field_value = $field['default'] ?? 0;
                    break;
                case 'key_select':
                    $field_value = null;
                    break;
                case 'multi_select':
                case 'tags':
                    $field_value = $flatten ? null : array();
                    break;
                case 'array':
                case 'boolean':
                case 'date':
                case 'text':
                case 'location':
                default:
                    $field_value = $field['default'] ?? null;
                    break;
            }
        }

        return $field_value;
    }

    /**
     * Get field value from snapshot result, taking in to account the field type
     * @param $result
     * @param $field_key
     * @param $type
     * @param $flatten
     * @return array|false|int|mixed|string
     */
    private static function get_snapshot_field_value( $result, $field_key, $type, $flatten, $field_settings, $locations )
    {
        $field_value = null;
        if ( key_exists( $field_key, $result ) ) {
            switch ( $type ) {
                case 'key_select':
                    if ( isset( $field_settings[$field_key]['default'] ) && isset( $field_settings[$field_key]['default'][$result[$field_key]] ) ) {
                        $field_value = $field_settings[$field_key]['default'][$result[$field_key]]['label'];
                    }
                break;
                case 'multi_select':
                case 'tags':
                case 'connection':
                    $field_value = $flatten ? implode( ',', $result[$field_key] ) : $result[$field_key];
                break;
                case 'user_select':
                    $field_value = $result[$field_key];
                break;
                case 'date':
                    $field_value = !empty( $result[$field_key] ) && is_numeric( $result[$field_key] ) ? gmdate( 'Y-m-d H:i:s', $result[$field_key] ) : $result[$field_key];
                break;
                case 'location':
                  // Map country and admin1 data from location_grid table to restrict
                  // location to only admin level 1 (first level within a country, like states/provinces)
                    $location_names = array_map(function ( $location ) use ( $locations ) {
                        if ( isset( $locations[$location] ) ) {
                            $grid_loc = $locations[$location];
                          // Try to return "{2-letter-country-code}-{admin1-name}"
                            if ( !empty( $grid_loc['admin1_name'] ) ) {
                                return $grid_loc['country_code'] . '-' . $grid_loc['admin1_name'];
                            }
                          // fall back to just country code
                            return $grid_loc['country_code'];
                        }
                        // if no grid data, return null for safety of not exposing PII
                        return null;
                    }, $result[$field_key]);

                  // Remove null and duplicates
                    $location_names = array_unique( array_filter( $location_names ) );

                    $field_value = $flatten ? implode( ',', $location_names ) : $location_names;
                break;
                case 'number':
                    $field_value = empty( $result[$field_key] ) ? '' : intval( $result[$field_key] );
                break;
                default:
                    $field_value = $result[$field_key];
                    if ( is_array( $field_value ) ) {
                        $field_value = json_encode( $field_value );
                    }
                break;
            }
        } else {
          // Set default/blank value
            switch ( $type ) {
                case 'number':
                    $field_value = $field['default'] ?? 0;
                break;
                case 'key_select':
                    $field_value = null;
                break;
                case 'multi_select':
                case 'tags':
                    $field_value = $flatten ? null : array();
                break;
                case 'array':
                case 'boolean':
                case 'date':
                case 'text':
                case 'location':
                default:
                    $field_value = $field['default'] ?? null;
                break;
            }
        }

        return $field_value;
    }

    protected static function get_current_site_base_url() {
        $url = str_replace( 'http://', '', home_url() );
        $url = str_replace( 'https://', '', $url );

        return trim( $url );
    }

    /**
     * Get all configurations
     * @return array
     */
    public static function get_configs() {
        $configurations_str = get_option( 'dt_data_reporting_configurations' );
        $configurations_int = json_decode( $configurations_str, true );
        $configurations_ext = apply_filters( 'dt_data_reporting_configurations', array() );

      // Merge locally-created and external configurations
        $configurations = array_merge( $configurations_int ?? [], $configurations_ext );

      // Filter out disabled configurations
        $configurations = array_filter($configurations, function ( $config ) {
            return isset( $config['active'] ) && $config['active'] == 1;
        });
        return $configurations;
    }

    /**
     * Get configuration by key
     * @param $config_key
     * @return mixed|null configuration
     */
    public static function get_config_by_key( $config_key ) {
        $configurations = self::get_configs();

        if ( isset( $configurations[$config_key] ) ) {
            return $configurations[$config_key];
        }

        return null;
    }

  /**
   * Get the last exported values for the given config.
   * [
   *   'config-key-1' => [
   *     'contacts' => 'last-value-exported',
   *     'contact_activity' => 'last-value-exported',
   *     'groups' => 'last-value-exported',
   *     'group_activity' => 'last-value-exported',
   *   ]
   * ]
   * @param $config_key
   * @return |null
   */
    public static function get_config_progress_by_key( $config_key ) {
        $configurations_str = get_option( 'dt_data_reporting_configurations_progress' );
        $configurations = json_decode( $configurations_str, true );

        if ( isset( $configurations[$config_key] ) ) {
            return $configurations[$config_key];
        }

        return [];
    }

  /**
   * Set last exported values for the given config
   * @param $config_key
   * @param $config_progress
   */
    public static function set_config_progress_by_key( $config_key, $config_progress ) {
        $configurations_str = get_option( 'dt_data_reporting_configurations_progress' );
        $configurations = json_decode( $configurations_str, true );

        $configurations[$config_key] = $config_progress;

        update_option( 'dt_data_reporting_configurations_progress', json_encode( $configurations ) );
    }

  /**
   * Set the last export value for a given data type in the given config
   * @param $data_type
   * @param $config_key
   * @param $item
   */
    public static function set_last_exported_value( $data_type, $config_key, $item ) {
        $value = null;

        $is_activity = str_contains( $data_type, '_activity' );
        $is_snapshots = str_contains( $data_type, '_snapshots' );

        // Which field do we use to determine last exported for each type
        if ( $is_activity ) {
            $value = $item['date'];
        } else if ( $is_snapshots ) {
            $value = $item['snapshot_date'];
        } else {
            $value = $item['last_modified'];
        }

        // If value is not empty, save it
        if ( !empty( $value ) ) {
            $config_progress = self::get_config_progress_by_key( $config_key );
            $config_progress[$data_type] = $value;
            self::set_config_progress_by_key( $config_key, $config_progress );
        }
    }

    /**
     * Store last export results in option in case of issue to debug
     * @param $data_type - contacts, contact_activity, groups, group_activity, etc.
     * @param $config_key
     * @param $results
     */
    public static function store_export_logs( $data_type, $config_key, $results ) {
        $export_logs_str = get_option( 'dt_data_reporting_export_logs' );
        $export_logs = json_decode( $export_logs_str, true );

        if ( !isset( $export_logs[$config_key] ) ) {
            $export_logs[$config_key] = array();
        }
        if ( !isset( $export_logs[$config_key][$data_type] ) ) {
            $export_logs[$config_key][$data_type] = array();
        }

        // add date to results
        if ( !isset( $results['date'] ) ) {
            $results['date'] = gmdate( 'Y-m-d H:i:s' );
        }
        $export_logs[$config_key][$data_type] = $results;

        update_option( 'dt_data_reporting_export_logs', json_encode( $export_logs ) );
    }

    /**
     * Send data to provider
     * @param $columns
     * @param $rows
     * @param $type
     * @param $config
     * @return array|void|WP_Error Object with success and messages keys
     */
    public static function send_data_to_provider( $columns, $rows, $type, $config ) {
        $provider = isset( $config['provider'] ) ? $config['provider'] : 'api';

        if ( $provider == 'api' ) {
            // return list of log messages (with type: error, success)
            $export_result = [
                'success' => false,
                'messages' => array(),
            ];

            // Only send to https endpoints whose host resolves to a public IP
            $url = $config['url'] ?? '';
            $host = wp_parse_url( $url, PHP_URL_HOST );
            $ip = $host ? gethostbyname( $host ) : '';
            if ( wp_parse_url( $url, PHP_URL_SCHEME ) !== 'https' || !filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
                $export_result['messages'][] = [
                    'type' => 'error',
                    'message' => __( 'Error: the endpoint URL must start with https:// and point to a public host.', 'disciple-tools-data-reporting' ),
                ];
                return $export_result;
            }

            // Get the settings for this data type from the config
            $type_configs = isset( $config['data_types'] ) ? $config['data_types'] : [];
            $type_config = isset( $type_configs[$type] ) ? $type_configs[$type] : [];
            $all_data = !isset( $type_config['all_data'] ) || boolval( $type_config['all_data'] );

            // Parse custom data: attempt JSON decode, fall back to raw string
            $custom = null;
            if ( isset( $config['custom'] ) && $config['custom'] !== '' ) {
                $custom_raw = $config['custom'];
                $custom_decoded = json_decode( $custom_raw, true );
                $custom = ( json_last_error() === JSON_ERROR_NONE ) ? $custom_decoded : $custom_raw;
            }

            $args = array(
                'method' => 'POST',
                'timeout'     => 45,
                'redirection' => 0,
                'headers' => array(
                    'Content-Type' => 'application/json; charset=utf-8'
                ),
                'body' => json_encode(array(
                    'configuration' => isset( $config['name'] ) ? $config['name'] : '',
                    'site' => self::get_current_site_base_url(),
                    'custom' => $custom,
                    'columns' => $columns,
                    'items' => $rows,
                    'type' => $type,
                    'truncate' => $all_data
                )),
            );

            // Add auth token if it is part of the config
            if ( isset( $config['token'] ) ) {
                $args['headers']['Authorization'] = 'Bearer ' . str_replace( [ "\r", "\n" ], '', $config['token'] );
            }

            // POST the data to the endpoint
            $result = wp_safe_remote_post( $url, $args );

            if ( is_wp_error( $result ) ) {
                // Handle endpoint error
                $error_message = $result->get_error_message() ?? '';
                dt_write_log( $error_message );
                $export_result['messages'][] = [
                    'type' => 'error',
                    'message' => "Error: $error_message",
                ];
            } else {
                // Success
                $status_code = wp_remote_retrieve_response_code( $result );
                $export_result['success'] = $status_code >= 200 && $status_code < 300;
                if ( !$export_result['success'] ) {
                    $export_result['messages'][] = [
                        'type' => 'error',
                        'message' => "Error: Status Code $status_code",
                    ];
                } else {
                    $export_result['messages'][] = [
                        'type' => 'success',
                        'message' => 'Success',
                    ];
                }
                // $result_body = json_decode($result['body']);
                $export_result['messages'][] = [
                    'message' => mb_substr( wp_strip_all_tags( wp_remote_retrieve_body( $result ) ), 0, 250 ),
                ];

                dt_activity_insert([
                    'action' => 'export',
                    'object_type' => $type,
                    'object_subtype' => 'non-pii',
                    'meta_key' => 'provider',
                    'meta_value' => $provider,
                    'object_note' => 'disciple-tools-data-reporting'
                ]);
            }
            return $export_result;
        } else {
            // fallback for using action with no return value. Filter is preferred to return success and log messages
            do_action( "dt_data_reporting_export_provider_$provider", $columns, $rows, $type, $config );

            // send data to provider to process and return success indicator and any log messages
            $provider_result = apply_filters( "dt_data_reporting_export_provider_$provider", $columns, $rows, $type, $config );
            // dt_write_log( 'provider_result: ' . json_encode( $provider_result ) );

            dt_activity_insert([
                'action' => 'export',
                'object_type' => $type,
                'object_subtype' => 'non-pii',
                'meta_key' => 'provider',
                'meta_value' => $provider,
                'object_note' => 'disciple-tools-data-reporting'
            ]);

            if ( is_bool( $provider_result ) ) {
                return [
                    'success' => $provider_result,
                ];
            }
            return $provider_result;
        }
    }

    /**
     * Run export to fetch data, send to provider, and log results
     * @param $config_key - ID of the saved configuration
     * @param $config - Saved configuration
     * @param $type - Data type to be exported
     * @param $provider_details
     * @return array|void|WP_Error
     */
    public static function run_export( $config_key, $config, $type, $provider_details ) {
        $provider = isset( $config['provider'] ) ? $config['provider'] : 'api';
        $flatten = false;
        $log_messages = array();
        if ( $provider == 'api' && empty( $config['url'] ) ) {
            $log_messages[] = [ 'message' => 'Configuration is missing endpoint URL' ];
        }
        if ( $provider != 'api' ) {
            if ( !empty( $provider_details ) && isset( $provider_details['flatten'] ) ) {
                $flatten = boolval( $provider_details['flatten'] );
            }
        }
        $log_messages[] = [ 'message' => 'Exporting to ' . $config['name'] ];

        // Run export based on the type of data requested
        $log_messages[] = [ 'message' => 'Fetching data...' ];
        [ $columns, $rows, $total ] = self::get_data( $type, $config_key, $flatten );
        $row_count = isset( $rows ) ? count( $rows ) : 0;
        $log_messages[] = [ 'message' => 'Exporting ' . $row_count . ' items from a total of ' . $total . '.' ];
        $log_messages[] = [ 'message' => 'Sending data to provider...' ];

        // Send data to provider
        $export_result = self::send_data_to_provider( $columns, $rows, $type, $config );
        // dt_write_log( json_encode( $export_result ) );

        // Merge log messages from above and from provider
        $export_result['messages'] = array_merge( $log_messages, isset( $export_result['messages'] ) ? $export_result['messages'] : [] );

        // If provider was successful, store the last value exported
        $success = isset( $export_result['success'] ) ? $export_result['success'] : boolval( $export_result );
        if ( $success && !empty( $rows ) ) {
            $last_item = array_slice( $rows, -1 )[0];
            self::set_last_exported_value( $type, $config_key, $last_item );
        }

        // Store the result of this export for debugging later
        self::store_export_logs( $type, $config_key, $export_result );

        return $export_result;
    }

    /**
     * Run all exports that are configured to be run automatically
     */
    public static function run_scheduled_exports() {
        dt_write_log( 'Running DT Data Reporting CRON task' );

        $configurations = self::get_configs();
        $providers = apply_filters( 'dt_data_reporting_providers', array() );

        // loop over configurations
        foreach ( $configurations as $config_key => $config ) {

            $provider = isset( $config['provider'] ) ? $config['provider'] : 'api';
            $provider_details = $provider != 'api' ? $providers[$provider] : array();
            $type_configs = isset( $config['data_types'] ) ? $config['data_types'] : [];

            // loop over each data type in each config
            foreach ( $type_configs as $type => $type_config ) {
                $schedule = isset( $type_config ) && isset( $type_config['schedule'] ) ? $type_config['schedule'] : '';
                // if scheduled export enabled, run export (get data, send to provider)
                if ( $schedule == 'daily' ) {
                    self::run_export( $config_key, $config, $type, $provider_details );
                }
            }
        }
    }

    /**
     * @param $fields
     * @return array
     */
    private static function build_columns( $fields, $type ): array
    {
        $columns = array();
        array_push($columns, array(
            'key' => 'id',
            'name' => 'ID',
            'type' => 'number',
            'bq_type' => 'INTEGER',
            'bq_mode' => 'NULLABLE',
            ), array(
            'key' => 'created',
            'name' => 'Created',
            'type' => 'date',
            'bq_type' => 'TIMESTAMP',
            'bq_mode' => 'NULLABLE',
        ));

        foreach ( $fields as $field_key => $field ) {
            if ( !self::is_exported_field( $type, $field_key, $field ) ) {
                continue;
            }

            $column = array(
                'key' => $field_key,
                'name' => $field['name'],
                'type' => $field['type'],
            );
            switch ( $field['type'] ) {
                case 'array':
                case 'location':
                case 'multi_select':
                case 'tags':
                    $column['bq_type'] = 'STRING';
                    $column['bq_mode'] = 'REPEATED';
                    break;
                case 'connection':
                case 'user_select':
                    $column['bq_type'] = 'INTEGER';
                    $column['bq_mode'] = 'REPEATED';
                    break;
                case 'date':
                    $column['bq_type'] = 'TIMESTAMP';
                    $column['bq_mode'] = 'NULLABLE';
                    break;
                case 'number':
                    $column['bq_type'] = 'INTEGER';
                    $column['bq_mode'] = 'NULLABLE';
                    break;
                case 'boolean':
                    $column['bq_type'] = 'BOOLEAN';
                    $column['bq_mode'] = 'NULLABLE';
                    break;
                case 'key_select':
                case 'text':
                default:
                    $column['bq_type'] = 'STRING';
                    $column['bq_mode'] = 'NULLABLE';
                    break;
            }
            if ( $field_key == 'last_modified' ) {
                $column['type'] = 'date';
                $column['bq_type'] = 'TIMESTAMP';
                $column['bq_mode'] = 'NULLABLE';

            }
            array_push( $columns, $column );
        }
        array_push($columns, array(
            'key' => 'site',
            'name' => 'Site',
            'type' => 'text',
            'bq_type' => 'STRING',
            'bq_mode' => 'NULLABLE',
        ));
        return $columns;
    }
}
