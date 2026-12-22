<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
} // Exit if accessed directly

/**
 * Core subscription management logic -> DT to MC
 */

/**
 * Subscriptions are changed by users who manage Mailchimp, or by code running without a user (the sync, integrations).
 */
function dt_mailchimp_can_manage_subscriptions(): bool {
    return ! get_current_user_id() || current_user_can( 'admin_mailchimp' ) || current_user_can( 'manage_dt' );
}

add_filter( 'dt_post_create_fields', 'dt_mailchimp_filter_subscription_fields', 10, 1 );
add_filter( 'dt_post_update_fields', 'dt_mailchimp_filter_subscription_fields', 10, 1 );
function dt_mailchimp_filter_subscription_fields( $fields ) {
    if ( ! isset( $fields['dt_mailchimp_subscribed_mc_lists'] ) ) {
        return $fields;
    }

    if ( ! dt_mailchimp_can_manage_subscriptions() ) {
        unset( $fields['dt_mailchimp_subscribed_mc_lists'] );
        return $fields;
    }

    // Only supported lists can be added
    if ( isset( $fields['dt_mailchimp_subscribed_mc_lists']['values'] ) && is_array( $fields['dt_mailchimp_subscribed_mc_lists']['values'] ) ) {
        $supported_mc_lists = fetch_supported_array( 'dt_mailchimp_mc_supported_lists' );
        $fields['dt_mailchimp_subscribed_mc_lists']['values'] = array_values( array_filter( $fields['dt_mailchimp_subscribed_mc_lists']['values'], function ( $list ) use ( $supported_mc_lists ) {
            return ! empty( $list['delete'] ) || ( isset( $list['value'] ) && in_array( $list['value'], $supported_mc_lists, true ) );
        } ) );
    }

    return $fields;
}

/**
 * A merge copies the lists of the archived record as the user who merges, so the filter above removes them for users
 * who can't manage subscriptions. These lists are already on a record, so they are copied here.
 */
add_action( 'dt_contact_merged', 'dt_mailchimp_copy_lists_on_merge', 10, 2 );
function dt_mailchimp_copy_lists_on_merge( $primary_post_id, $archived_post_id ) {
    if ( dt_mailchimp_can_manage_subscriptions() ) {
        return;
    }
    $archived_lists = array_intersect(
        get_post_meta( $archived_post_id, 'dt_mailchimp_subscribed_mc_lists' ),
        fetch_supported_array( 'dt_mailchimp_mc_supported_lists' )
    );
    foreach ( array_diff( $archived_lists, get_post_meta( $primary_post_id, 'dt_mailchimp_subscribed_mc_lists' ) ) as $list_id ) {
        add_post_meta( $primary_post_id, 'dt_mailchimp_subscribed_mc_lists', $list_id );
    }
}

add_action( 'dt_post_updated', 'dt_mailchimp_auto_subscribe', 10, 5 );
function dt_mailchimp_auto_subscribe( $post_type, $post_id, $initial_fields, $existing_post, $post ) {

    // Only concerned with mailchimp list selections
    if ( ! wp_doing_cron() && dt_mailchimp_can_manage_subscriptions() ) {
        if ( isset( $initial_fields['dt_mailchimp_subscribed_mc_lists']['values'] ) ) {
            $subscribed_mc_lists = dt_mailchimp_filter_subscription_fields( $initial_fields )['dt_mailchimp_subscribed_mc_lists']['values'] ?? [];
            $saved_mc_lists      = $post['dt_mailchimp_subscribed_mc_lists'] ?? [];
            dt_mailchimp_logging_add( 'Executing DT -> MC subscription update request' );

            // Iterate through list, updating Mailchimp subscription status based on current state.
            foreach ( $subscribed_mc_lists as $list ) {

                try {
                    $mc_list_id = $list['value'];
                    $status     = ( isset( $list['delete'] ) && $list['delete'] ) ? 'unsubscribed' : 'subscribed';

                    // Only send changes that were saved on the record
                    if ( in_array( $mc_list_id, $saved_mc_lists, true ) !== ( $status === 'subscribed' ) ) {
                        continue;
                    }
                    dt_mailchimp_logging_add( 'Processing MC List ID: '. $mc_list_id . ' with status: ' . $status );

                    // As a single dt record could be linked to multiple mc records, ensure to fetch all mc records!
                    $mc_records = fetch_mc_record_by_email( $existing_post, $mc_list_id, false );

                    if ( empty( $mc_records ) ) {
                        dt_mailchimp_logging_add( 'No corresponding MC Records Found!' );

                        // If no link records are found, then attempt to find by hidden id field
                        $mc_record = Disciple_Tools_Mailchimp_API::find_list_member_by_hidden_id_fields( $mc_list_id, $post_id );
                        if ( ! empty( $mc_record ) ) {
                            $mc_records = array( $mc_record );
                        } else {
                            $mc_records = array();
                        }
                    } else {
                        dt_mailchimp_logging_add( 'Found '. count( $mc_records ) .' corresponding MC Records!' );
                    }

                    $hidden_id_field_tag = Disciple_Tools_Mailchimp_API::get_default_list_hidden_id_field();
                    dt_mailchimp_logging_add( 'Hidden ID Field Tag: '. $hidden_id_field_tag );

                    // Iterate through each mc record
                    foreach ( $mc_records as $mc_record ) {
                        if ( ! empty( $mc_record ) ) {

                            // Ensure the linked mc record's hidden id field matches dt record id
                            if ( isset( $mc_record->merge_fields->{$hidden_id_field_tag} ) && strval( $mc_record->merge_fields->{$hidden_id_field_tag} ) === strval( $post_id ) ) {

                                // Only update if there is a subscription mismatch!
                                if ( strtolower( $mc_record->status ) !== $status ) {

                                    // Prepare update payload
                                    $payload = [
                                        'status' => $status
                                    ];

                                    // Dispatch update payload
                                    $updated_mc_record = Disciple_Tools_Mailchimp_API::update_list_member( $mc_list_id, $mc_record->id, $payload );

                                    if ( ! empty( $updated_mc_record ) ) {
                                        update_list_option_value( $mc_list_id, 'dt_to_mc_last_sync_run', time() );
                                        update_list_option_value( $mc_list_id, 'log', '' );
                                        update_option( 'dt_mailchimp_subscribe_debug', '' );
                                        dt_mailchimp_logging_add( 'Updated MC record [' . $updated_mc_record->id . '] subscription status, based on dt record [id:' . $post_id . ', post type: ' . $post_type . ']' );

                                    } else {
                                        update_option( 'dt_mailchimp_subscribe_debug', 'Auto-Subscribe sync failed for mc list ' . $mc_list_id . ' record [id:' . $mc_record->id . '] based on dt record [id:' . $post_id . ', post type: ' . $post_type . ']' );
                                        update_list_option_value( $mc_list_id, 'log', 'Auto-Subscribe sync failed for mc record [id:' . $mc_record->id . '] based on dt record [id:' . $post_id . ', post type: ' . $post_type . ']' );
                                        dt_mailchimp_logging_add( 'Auto-Subscribe sync failed for mc list ' . $mc_list_id . ' record [' . $mc_record->id . '] based on dt record [id:' . $post_id . ', post type: ' . $post_type . ']' );
                                    }
                                } else {
                                    dt_mailchimp_logging_add( 'No subscription mismatch detected!' );
                                }
                            } else {
                                dt_mailchimp_logging_add( 'Linked mc record [' . $mc_record->id . '] does not contain a hidden ' . $post_type . ' dt post id of -> ' . $post_id );
                            }
                        } else {
                            dt_mailchimp_logging_add( 'Empty MC Records Found!' );
                        }
                    }
                } catch ( Exception $exception ) {
                    dt_mailchimp_logging_add( 'Exception: ' . $exception->getMessage() );
                }
            }
        }
    }
}
