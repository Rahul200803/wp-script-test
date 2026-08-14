<?php
// Place beside wp-load.php. Export the four Excel columns as CSV before running.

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
	exit( "Usage:\n  Dry run: php update-internal-links.php recommendations.csv\n  Apply:   php update-internal-links.php recommendations.csv apply\n" );
}

require_once $wp_load;

function dg_link_update_clean_url( $url ) {
	$url = html_entity_decode( trim( $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$url = dg_link_update_normalize_blog_path( $url );
	return strtolower( untrailingslashit( $url ) );
}

function dg_link_update_normalize_blog_path( $url ) {
	return preg_replace_callback(
		'#/blogs?(?=/|$)#i',
		static function ( $match ) {
			return strtolower( $match[0] );
		},
		$url
	);
}

function dg_link_update_clean_anchor_text( $text ) {
	$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
}

function dg_link_update_anchor_similarity( $actual, $expected ) {
	$actual   = dg_link_update_clean_anchor_text( $actual );
	$expected = dg_link_update_clean_anchor_text( $expected );

	if ( '' === $actual || '' === $expected ) {
		return 0;
	}

	similar_text( $actual, $expected, $percentage );
	return round( $percentage, 2 );
}

function dg_link_update_is_missing_anchor( $text ) {
	$text = dg_link_update_clean_anchor_text( $text );
	$text = trim( $text, " \t\n\r\0\x0B()[]{}" );

	return in_array( $text, array( 'no anchor text', 'no anchor tag', 'none', 'n/a' ), true );
}

function dg_link_update_find_source_post( $url ) {
	$post_id = (int) url_to_postid( strtolower( dg_link_update_normalize_blog_path( $url ) ) );
	$post    = $post_id ? get_post( $post_id ) : null;

	if ( ! $post instanceof WP_Post ) {
		return null;
	}

	if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
		return null;
	}

	return dg_link_update_clean_url( get_permalink( $post_id ) ) === dg_link_update_clean_url( $url ) ? $post : null;
}

function dg_link_update_replace_matching_link( $content, $purge_url, $anchor_text, $destination_url, &$count, &$scores ) {
	$count = 0;
	$scores = array();

	if ( dg_link_update_is_missing_anchor( $anchor_text ) ) {
		return $content;
	}

	return preg_replace_callback(
		'/<a\b([^>]*?)\bhref\s*=\s*(["\'])(.*?)\2([^>]*)>(.*?)<\/a>/is',
		static function ( $match ) use ( $purge_url, $anchor_text, $destination_url, &$count, &$scores ) {
			if ( dg_link_update_clean_url( $match[3] ) !== dg_link_update_clean_url( $purge_url ) ) {
				return $match[0];
			}

			$score = dg_link_update_anchor_similarity( $match[5], $anchor_text );

			if ( $score < 80 ) {
				return $match[0];
			}

			++$count;
			$scores[] = $score;
			$destination_url = dg_link_update_normalize_blog_path( $destination_url );
			return '<a' . $match[1] . 'href=' . $match[2] . esc_url( $destination_url ) . $match[2] . $match[4] . '>' . $match[5] . '</a>';
		},
		$content
	);
}

$handle = fopen( $csv_file, 'r' );
$header = fgetcsv( $handle );

if ( false === $header ) {
	exit( "ERROR: The CSV is empty.\n" );
}

$header = array_map(
	static function ( $value ) {
		return strtolower( trim( preg_replace( '/^\xEF\xBB\xBF/', '', $value ) ) );
	},
	$header
);

$aliases = array(
	'purge'       => array( 'purge url' ),
	'source'      => array( 'linked from (source url)', 'linked from', 'source url' ),
	'anchor'      => array( 'current anchor text', 'current anchor tag', 'anchor text' ),
	'destination' => array( 'recommended destination url', 'destination url' ),
);

$columns = array();

foreach ( $aliases as $name => $possible_headers ) {
	foreach ( $possible_headers as $possible_header ) {
		$index = array_search( $possible_header, $header, true );

		if ( false !== $index ) {
			$columns[ $name ] = $index;
			break;
		}
	}
}

if ( 4 !== count( $columns ) ) {
	exit( "ERROR: CSV headers must include Purge URL, Linked From (Source URL), Current Anchor Text, and Recommended Destination URL.\n" );
}

$recommendations = array();
$invalid_rows    = 0;

while ( false !== ( $row = fgetcsv( $handle ) ) ) {
	$purge      = isset( $row[ $columns['purge'] ] ) ? trim( $row[ $columns['purge'] ] ) : '';
	$source     = isset( $row[ $columns['source'] ] ) ? trim( $row[ $columns['source'] ] ) : '';
	$anchor     = isset( $row[ $columns['anchor'] ] ) ? trim( $row[ $columns['anchor'] ] ) : '';
	$destination = isset( $row[ $columns['destination'] ] ) ? trim( $row[ $columns['destination'] ] ) : '';

	if ( ! filter_var( $purge, FILTER_VALIDATE_URL ) || ! filter_var( $source, FILTER_VALIDATE_URL ) || ! filter_var( $destination, FILTER_VALIDATE_URL ) || '' === $anchor ) {
		++$invalid_rows;
		continue;
	}

	$key = implode( '|', array( dg_link_update_clean_url( $source ), dg_link_update_clean_url( $purge ), dg_link_update_clean_anchor_text( $anchor ), dg_link_update_clean_url( $destination ) ) );
	$recommendations[ $source ][ $key ] = compact( 'purge', 'anchor', 'destination' );
}

fclose( $handle );

$stats = array(
	'source_pages'          => count( $recommendations ),
	'recommendations'       => array_sum( array_map( 'count', $recommendations ) ),
	'would_replace'         => 0,
	'replaced'              => 0,
	'already_updated'       => 0,
	'not_found_in_content'  => 0,
	'non_editable_sources'  => 0,
	'invalid_csv_rows'      => $invalid_rows,
	'errors'                => 0,
);

echo $apply ? "LIVE MODE\n" : "DRY RUN: no content will be changed.\n";
echo "Checking {$stats['recommendations']} recommendations across {$stats['source_pages']} source URLs.\n\n";

foreach ( $recommendations as $source_url => $items ) {
	$post = dg_link_update_find_source_post( $source_url );

	if ( ! $post ) {
		++$stats['non_editable_sources'];
		echo "[SKIPPED SOURCE] Not an editable post/page | {$source_url}\n";
		continue;
	}

	$original_content = $post->post_content;
	$updated_content  = $original_content;
	$source_changes   = 0;

	foreach ( $items as $item ) {
		if ( dg_link_update_is_missing_anchor( $item['anchor'] ) ) {
			++$stats['not_found_in_content'];
			echo "[SKIPPED] Missing anchor text placeholder | {$item['anchor']} | {$source_url}\n";
			continue;
		}

		$replacement_count = 0;
		$scores            = array();
		$updated_content   = dg_link_update_replace_matching_link( $updated_content, $item['purge'], $item['anchor'], $item['destination'], $replacement_count, $scores );

		if ( $replacement_count > 0 ) {
			$source_changes += $replacement_count;
			echo "[MATCH] {$replacement_count} link(s) | similarity " . implode( '%, ', $scores ) . "% | {$item['anchor']} | {$item['purge']} -> {$item['destination']}\n";
			continue;
		}

		if ( false !== stripos( $updated_content, $item['destination'] ) && false === stripos( $updated_content, $item['purge'] ) ) {
			++$stats['already_updated'];
			echo "[ALREADY UPDATED] {$item['anchor']} | {$source_url}\n";
		} else {
			++$stats['not_found_in_content'];
			echo "[NOT FOUND] Link and anchor did not match post content | {$item['anchor']} | {$source_url}\n";
		}
	}

	if ( 0 === $source_changes ) {
		continue;
	}

	if ( ! $apply ) {
		$stats['would_replace'] += $source_changes;
		continue;
	}

	$result = wp_update_post(
		array(
			'ID'           => $post->ID,
			'post_content' => $updated_content,
		),
		true
	);

	if ( is_wp_error( $result ) ) {
		++$stats['errors'];
		echo "[ERROR] {$result->get_error_message()} | {$source_url}\n";
		continue;
	}

	$stats['replaced'] += $source_changes;
	echo "[UPDATED] Post ID {$post->ID}; {$source_changes} link(s) replaced | {$source_url}\n";
}

echo "\nSUMMARY\n";

foreach ( $stats as $label => $value ) {
	echo str_pad( $label, 24 ) . ": {$value}\n";
}

exit( $stats['errors'] > 0 ? 1 : 0 );
