<?php
// Place beside wp-load.php. Export Excel as CSV before running this script.

if ( PHP_SAPI !== 'cli' ) {
	exit( "This script can only be run from the command line.\n" );
}

$csv_file = isset( $argv[1] ) ? $argv[1] : '';
$apply    = isset( $argv[2] ) && 'apply' === strtolower( $argv[2] );
$wp_load  = __DIR__ . '/wp-load.php';

if ( ! file_exists( $wp_load ) ) {
	exit( "ERROR: Place this script beside wp-load.php.\n" );
}

if ( '' === $csv_file || ! is_readable( $csv_file ) ) {
	exit( "Usage:\n  Dry run: php unpublish-posts-safe.php posts.csv\n  Apply:   php unpublish-posts-safe.php posts.csv apply\n" );
}

require_once $wp_load;

function normalize_host( $url ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	return preg_replace( '/^www\./', '', $host );
}

function normalize_path( $url ) {
	$path = wp_parse_url( $url, PHP_URL_PATH );
	return is_string( $path ) ? '/' . trim( rawurldecode( $path ), '/' ) : '';
}

function category_matches( $post_id, $expected_categories ) {

    // Split CSV value by |
    // Example: analytics|data-management
    // becomes: ['analytics', 'data-management']
    $expected = array_filter(
        array_map(
            'sanitize_title',
            array_map( 'trim', explode( '|', $expected_categories ) )
        )
    );

    if ( empty( $expected ) ) {
        return false;
    }

    // Get all categories assigned to this WordPress post.
    $post_categories = get_the_category( $post_id );

    $actual_categories = array();

    foreach ( $post_categories as $category ) {
        $actual_categories[] = sanitize_title( $category->slug );
        $actual_categories[] = sanitize_title( $category->name );
    }

    $actual_categories = array_unique( $actual_categories );

    // ALL categories from the CSV must exist on the post.
    foreach ( $expected as $expected_category ) {
        if ( ! in_array( $expected_category, $actual_categories, true ) ) {
            return false;
        }
    }

    return true;
}

function find_post( $url ) {
	$target_path = normalize_path( $url );
	$post_id     = (int) url_to_postid( $url );

	if ( $post_id > 0 ) {
		$post = get_post( $post_id );

		if ( $post instanceof WP_Post && 'post' === $post->post_type && normalize_path( get_permalink( $post_id ) ) === $target_path ) {
			return $post;
		}
	}

	$slug = sanitize_title( basename( $target_path ) );
	$ids  = get_posts(
		array(
			'name'           => $slug,
			'post_type'      => 'post',
			'post_status'    => array_keys( get_post_stati() ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);

	$matches = array();

	foreach ( $ids as $id ) {
		$post = get_post( $id );

		if ( 'publish' !== $post->post_status || normalize_path( get_permalink( $id ) ) === $target_path ) {
			$matches[] = $post;
		}
	}

	return 1 === count( $matches ) ? $matches[0] : null;
}

$handle = fopen( $csv_file, 'r' );
$rows   = array();
$line   = 0;

while ( false !== ( $columns = fgetcsv( $handle ) ) ) {
	++$line;

	$url      = isset( $columns[0] ) ? trim( preg_replace( '/^\xEF\xBB\xBF/', '', $columns[0] ) ) : '';
	$category = isset( $columns[1] ) ? trim( $columns[1] ) : '';

	if ( 1 === $line && false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
		continue;
	}

	if ( '' === $url && '' === $category ) {
		continue;
	}

	if ( false === filter_var( $url, FILTER_VALIDATE_URL ) || '' === $category ) {
		echo "[INVALID] CSV row {$line}: URL or category is missing/invalid.\n";
		continue;
	}

	$rows[ $url ] = $category;
}

fclose( $handle );

$stats = array(
	'total'               => count( $rows ),
	'would_unpublish'     => 0,
	'unpublished'         => 0,
	'already_unpublished' => 0,
	'skipped'             => 0,
	'errors'              => 0,
);

$site_host = normalize_host( home_url() );

echo $apply ? "LIVE MODE\n" : "DRY RUN: no posts will be changed.\n";
echo "Checking {$stats['total']} CSV entries.\n\n";

foreach ( $rows as $url => $category ) {
	if ( normalize_host( $url ) !== $site_host ) {
		++$stats['skipped'];
		echo "[SKIPPED] URL hostname does not match this WordPress site | {$url}\n";
		continue;
	}

	// url -> wordpress id 
	$post = find_post( $url );

	if ( ! $post ) {
		++$stats['skipped'];
		echo "[SKIPPED] Post not found or URL is ambiguous | {$url}\n";
		continue;
	}

	if ( ! category_matches( $post->ID, $category ) ) {
		++$stats['skipped'];
		echo "[SKIPPED] Category mismatch | ID {$post->ID} | {$url}\n";
		continue;
	}

	if ( 'publish' !== $post->post_status ) {
		++$stats['already_unpublished'];
		echo "[UNPUBLISHED] Already {$post->post_status} | ID {$post->ID} | {$url}\n";
		continue;
	}

	if ( ! $apply ) {
		++$stats['would_unpublish'];
		echo "[PUBLISHED] Would unpublish | ID {$post->ID} | {$post->post_title} | {$url}\n";
		continue;
	}

	$result = wp_update_post(
		array(
			'ID'          => $post->ID,
			'post_status' => 'draft',
		),
		true
	);

	clean_post_cache( $post->ID );

	if ( is_wp_error( $result ) || 'draft' !== get_post_status( $post->ID ) ) {
		++$stats['errors'];
		$message = is_wp_error( $result ) ? $result->get_error_message() : 'status verification failed';
		echo "[ERROR] {$message} | ID {$post->ID} | {$url}\n";
		continue;
	}

	++$stats['unpublished'];
	echo "[SUCCESS] Changed to draft | ID {$post->ID} | {$post->post_title} | {$url}\n";
}

echo "\nSUMMARY\n";

foreach ( $stats as $label => $value ) {
	echo str_pad( $label, 22 ) . ": {$value}\n";
}

exit( $stats['errors'] > 0 ? 1 : 0 );
