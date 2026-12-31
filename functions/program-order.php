<?php
/**
 * Custom program order for a program category (ASD-1006).
 *
 * Adds a "Program Order" field to the program category edit screen. Programs picked there are
 * listed first on the category page, in that order. Programs that aren't picked follow in the
 * usual start date order, and categories with nothing picked are not affected at all.
 */

const READ_REC_PROGRAM_ORDER_FIELD     = 'program_order';
const READ_REC_PROGRAM_ORDER_FIELD_KEY = 'field_read_rec_program_order';
const READ_REC_PROGRAM_ORDER_QUERY_VAR = 'read_rec_program_order_term';

/**
 * Register the drag and drop field on the program category edit screen.
 */
function read_rec_register_program_order_field() {
	acf_add_local_field_group( array(
		'key'      => 'group_read_rec_program_order',
		'title'    => __( 'Program Order', 'read-rec' ),
		'fields'   => array(
			array(
				'key'           => READ_REC_PROGRAM_ORDER_FIELD_KEY,
				'label'         => __( 'Program Order', 'read-rec' ),
				'name'          => READ_REC_PROGRAM_ORDER_FIELD,
				'type'          => 'relationship',
				'instructions'  => __( 'Click programs on the left to add them, then drag them on the right into the order they should appear. Programs you leave out are listed after these by start date. Remove them all to go back to start date order.', 'read-rec' ),
				'post_type'     => array( 'tribe_events' ),
				'filters'       => array( 'search' ),
				'return_format' => 'id',
			),
		),
		'location' => array(
			array(
				array(
					'param'    => 'taxonomy',
					'operator' => '==',
					'value'    => 'tribe_events_cat',
				),
			),
		),
	) );
}

add_action( 'acf/init', 'read_rec_register_program_order_field' );

/**
 * Only offer current and upcoming programs from the category being edited.
 *
 * @param array $args The WP_Query arguments for the field's choices.
 * @param array $field The field settings.
 * @param int|string $post_id The object being edited, "term_123" for a category.
 *
 * @return array
 */
function read_rec_program_order_choices( $args, $field, $post_id ) {
	if ( ! preg_match( '/^term_(\d+)$/', (string) $post_id, $matches ) ) {
		return $args;
	}

	// Have The Events Calendar leave this query alone, so it returns post IDs and not occurrence IDs.
	$args['tec_events_ignore'] = true;

	$args['post_status'] = 'publish';
	$args['tax_query']   = array(
		array(
			'taxonomy' => 'tribe_events_cat',
			'terms'    => (int) $matches[1],
		),
	);
	$args['meta_query']  = array(
		array(
			'key'     => '_EventEndDate',
			'value'   => current_time( 'mysql' ),
			'compare' => '>=',
			'type'    => 'DATETIME',
		),
	);

	return $args;
}

add_filter( 'acf/fields/relationship/query/key=' . READ_REC_PROGRAM_ORDER_FIELD_KEY, 'read_rec_program_order_choices', 10, 3 );

/**
 * Save post IDs only.
 *
 * The Events Calendar can hand out occurrence IDs in place of post IDs, and those change when a
 * program's dates are edited.
 *
 * @param mixed $value The picked program IDs.
 *
 * @return mixed
 */
function read_rec_save_program_order( $value ) {
	if ( ! is_array( $value ) || ! class_exists( '\TEC\Events\Custom_Tables\V1\Models\Occurrence' ) ) {
		return $value;
	}

	return array_map( array( '\TEC\Events\Custom_Tables\V1\Models\Occurrence', 'normalize_id' ), $value );
}

add_filter( 'acf/update_value/key=' . READ_REC_PROGRAM_ORDER_FIELD_KEY, 'read_rec_save_program_order' );

/**
 * Get the program post IDs picked for a category, in order.
 *
 * @param int $term_id The program category ID.
 *
 * @return int[]
 */
function read_rec_get_program_order( $term_id ) {
	$ids = (array) get_term_meta( $term_id, READ_REC_PROGRAM_ORDER_FIELD, true );

	return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
}

/**
 * Flag the list view query of a category that has a custom order.
 *
 * Past programs keep their date order.
 *
 * @param array $repository_args The arguments used to fetch the programs.
 * @param Tribe__Context|null $context The view context.
 *
 * @return array
 */
function read_rec_flag_program_order_query( $repository_args, $context = null ) {
	if ( ! $context || 'past' === $context->get( 'event_display_mode' ) ) {
		return $repository_args;
	}

	$slugs = array_filter( (array) $context->get( 'tribe_events_cat', array() ) );

	if ( 1 !== count( $slugs ) ) {
		return $repository_args;
	}

	$term = get_term_by( 'slug', reset( $slugs ), 'tribe_events_cat' );

	if ( $term instanceof WP_Term && read_rec_get_program_order( $term->term_id ) ) {
		$repository_args[ READ_REC_PROGRAM_ORDER_QUERY_VAR ] = $term->term_id;
	}

	return $repository_args;
}

add_filter( 'tribe_events_views_v2_view_list_repository_args', 'read_rec_flag_program_order_query', 10, 2 );

/**
 * Put the picked programs first in the flagged query, ahead of the existing date order.
 *
 * Sorting in the query, not in the template, keeps the order right across pages. Don't move this to
 * posts_orderby: The Events Calendar rewrites that clause and unhooks itself while the filter runs,
 * which makes WordPress skip the callback that comes after it.
 *
 * @param array $clauses The SQL clauses of the query.
 * @param WP_Query $query The query being run.
 *
 * @return array
 */
function read_rec_program_order_clauses( $clauses, $query ) {
	$term_id = $query->get( READ_REC_PROGRAM_ORDER_QUERY_VAR );
	$ids     = $term_id ? read_rec_get_program_order( (int) $term_id ) : array();

	if ( ! $ids ) {
		return $clauses;
	}

	global $wpdb;

	$list    = implode( ',', $ids );
	$custom  = "FIELD({$wpdb->posts}.ID,{$list}) = 0, FIELD({$wpdb->posts}.ID,{$list})";
	$orderby = trim( (string) $clauses['orderby'] );

	$clauses['orderby'] = $orderby === '' ? $custom : "{$custom}, {$orderby}";

	return $clauses;
}

add_filter( 'posts_clauses', 'read_rec_program_order_clauses', 10, 2 );

/**
 * Whether the listed programs run in month order.
 *
 * Month headings only make sense when they do. A custom order can put May before April.
 *
 * @param array $events The programs being listed.
 *
 * @return bool
 */
function read_rec_programs_in_month_order( $events ) {
	$previous = '';

	foreach ( $events as $event ) {
		$month = tribe_get_event( $event )->dates->start_display->format( 'Y-m' );

		if ( $month < $previous ) {
			return false;
		}

		$previous = $month;
	}

	return true;
}

/**
 * Keep the page title's date range in date order.
 *
 * The Events Calendar builds "Programs from X - Y" from the first and last programs listed, which
 * comes out backwards when a custom order lists a later program first.
 *
 * @param string $title The view title.
 * @param bool $depth Whether to include the linked title.
 * @param Tribe__Context $context The view context.
 * @param array $posts The programs being listed.
 *
 * @return string
 */
function read_rec_program_order_title( $title, $depth, $context, $posts = array() ) {
	if ( empty( $posts ) || ! is_array( $posts ) || ! isset( read_rec_flag_program_order_query( array(), $context )[ READ_REC_PROGRAM_ORDER_QUERY_VAR ] ) ) {
		return $title;
	}

	$sorted = $posts;
	usort( $sorted, function ( $a, $b ) {
		return strcmp( tribe_get_start_date( $a, true, 'Y-m-d H:i:s' ), tribe_get_start_date( $b, true, 'Y-m-d H:i:s' ) );
	} );

	$builder = '\Tribe\Events\Views\V2\Template\Title';
	$date    = $context->get( 'event_date', false );

	return str_replace(
		$builder::build_post_range_title( $context, $date, $posts ),
		$builder::build_post_range_title( $context, $date, $sorted ),
		$title
	);
}

add_filter( 'tribe_events_v2_view_title', 'read_rec_program_order_title', 10, 4 );
