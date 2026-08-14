<?php
// Place beside wp-load.php. Always run without "apply" first.

if ( PHP_SAPI !== 'cli' ) {
	exit( "This script can only be run from the command line.\n" );
}

$links_csv   = isset( $argv[1] ) ? $argv[1] : '';
$posts_csv   = isset( $argv[2] ) ? $argv[2] : '';
$apply       = isset( $argv[3] ) && 'apply' === strtolower( $argv[3] );
$wp_load     = __DIR__ . '/wp-load.php';

if ( ! file_exists( $wp_load ) ) {
	exit( "ERROR: Place this script beside wp-load.php.\n" );
}

if ( ! is_readable( $links_csv ) || ! is_readable( $posts_csv ) ) {
	exit(
		"Usage:\n" .
		"  Dry run: php wordpress-purge-workflow.php recommendations.csv posts.csv\n" .
		"  Apply:   php wordpress-purge-workflow.php recommendations.csv posts.csv apply\n"
	);
}

require_once $wp_load;

function dg_purge_lower( $value ) {
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
}

function dg_purge_clean_url( $url ) {
	$url = html_entity_decode( trim( $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$url = dg_purge_normalize_blog_path( $url );
	return dg_purge_lower( untrailingslashit( $url ) );
}

function dg_purge_normalize_blog_path( $url ) {
	return preg_replace_callback(
		'#/blogs?(?=/|$)#i',
		static function ( $match ) {
			return strtolower( $match[0] );
		},
		$url
	);
}

function dg_purge_clean_text( $text ) {
	$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return dg_purge_lower( trim( preg_replace( '/\s+/u', ' ', $text ) ) );
}

function dg_purge_host( $url ) {
	$host = dg_purge_lower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	return preg_replace( '/^www\./', '', $host );
}

function dg_purge_path( $url ) {
	$path = wp_parse_url( $url, PHP_URL_PATH );
	return is_string( $path ) ? dg_purge_lower( '/' . trim( rawurldecode( $path ), '/' ) ) : '';
}

function dg_purge_missing_anchor( $text ) {
	$text = trim( dg_purge_clean_text( $text ), " \t\n\r\0\x0B()[]{}" );
	return in_array( $text, array( 'no anchor text', 'no anchor tag', 'none', 'n/a' ), true );
}

function dg_purge_anchor_score( $actual, $expected ) {
	$actual   = dg_purge_clean_text( $actual );
	$expected = dg_purge_clean_text( $expected );

	if ( '' === $actual || '' === $expected ) {
		return 0;
	}

	similar_text( $actual, $expected, $percentage );
	return round( $percentage, 2 );
}

function dg_purge_find_content( $url ) {
	$post_id = (int) url_to_postid( dg_purge_lower( dg_purge_normalize_blog_path( $url ) ) );
	$post    = $post_id ? get_post( $post_id ) : null;

	if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
		return null;
	}

	return dg_purge_clean_url( get_permalink( $post_id ) ) === dg_purge_clean_url( $url ) ? $post : null;
}

function dg_purge_find_post( $url ) {
	$target_path = dg_purge_path( $url );
	$post_id     = (int) url_to_postid( dg_purge_lower( dg_purge_normalize_blog_path( $url ) ) );

	if ( $post_id > 0 ) {
		$post = get_post( $post_id );
		if ( $post instanceof WP_Post && 'post' === $post->post_type && dg_purge_path( get_permalink( $post_id ) ) === $target_path ) {
			return $post;
		}
	}

	$ids = get_posts(
		array(
			'name'           => sanitize_title( basename( $target_path ) ),
			'post_type'      => 'post',
			'post_status'    => array_keys( get_post_stati() ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);

	$matches = array();
	foreach ( $ids as $id ) {
		$post = get_post( $id );
		if ( 'publish' !== $post->post_status || dg_purge_path( get_permalink( $id ) ) === $target_path ) {
			$matches[] = $post;
		}
	}

	return 1 === count( $matches ) ? $matches[0] : null;
}

function dg_purge_categories_match( $post_id, $csv_categories ) {
	$expected = array_filter( array_map( 'sanitize_title', array_map( 'trim', explode( '|', $csv_categories ) ) ) );
	$actual   = array();

	foreach ( get_the_category( $post_id ) as $category ) {
		$actual[] = sanitize_title( $category->slug );
		$actual[] = sanitize_title( $category->name );
	}

	return ! empty( $expected ) && empty( array_diff( $expected, array_unique( $actual ) ) );
}

function dg_purge_replace_link( $content, $item, &$count, &$scores ) {
	$count  = 0;
	$scores = array();

	return preg_replace_callback(
		'/<a\b([^>]*?)\bhref\s*=\s*(["\'])(.*?)\2([^>]*)>(.*?)<\/a>/is',
		static function ( $match ) use ( $item, &$count, &$scores ) {
			if ( dg_purge_clean_url( $match[3] ) !== dg_purge_clean_url( $item['purge'] ) ) {
				return $match[0];
			}

			$score = dg_purge_anchor_score( $match[5], $item['anchor'] );
			if ( $score < 80 ) {
				return $match[0];
			}

			++$count;
			$scores[] = $score;
			$destination = dg_purge_normalize_blog_path( $item['destination'] );
			return '<a' . $match[1] . 'href=' . $match[2] . esc_url( $destination ) . $match[2] . $match[4] . '>' . $match[5] . '</a>';
		},
		$content
	);
}

function dg_purge_read_link_csv( $file, &$invalid, &$conflicts ) {
	$handle = fopen( $file, 'r' );
	$header = fgetcsv( $handle );
	$invalid = 0;
	$conflicts = 0;

	if ( false === $header ) {
		throw new RuntimeException( 'Recommendations CSV is empty.' );
	}

	$header = array_map( static function ( $value ) {
		return dg_purge_lower( trim( preg_replace( '/^\xEF\xBB\xBF/', '', $value ) ) );
	}, $header );

	$aliases = array(
		'purge'       => array( 'purge url' ),
		'source'      => array( 'linked from (source url)', 'linked from', 'source url' ),
		'anchor'      => array( 'current anchor text', 'current anchor tag', 'anchor text' ),
		'destination' => array( 'recommended destination url', 'destination url' ),
	);
	$columns = array();

	foreach ( $aliases as $name => $names ) {
		foreach ( $names as $candidate ) {
			$index = array_search( $candidate, $header, true );
			if ( false !== $index ) {
				$columns[ $name ] = $index;
				break;
			}
		}
	}

	if ( 4 !== count( $columns ) ) {
		fclose( $handle );
		throw new RuntimeException( 'Recommendations CSV is missing one or more required headers.' );
	}

	$items = array();
	$mappings = array();
	while ( false !== ( $row = fgetcsv( $handle ) ) ) {
		$purge = trim( $row[ $columns['purge'] ] ?? '' );
		$source = trim( $row[ $columns['source'] ] ?? '' );
		$anchor = trim( $row[ $columns['anchor'] ] ?? '' );
		$destination = trim( $row[ $columns['destination'] ] ?? '' );

		if ( ! filter_var( $purge, FILTER_VALIDATE_URL ) || ! filter_var( $source, FILTER_VALIDATE_URL ) || ! filter_var( $destination, FILTER_VALIDATE_URL ) || '' === $anchor ) {
			++$invalid;
			continue;
		}

		$key = implode( '|', array( dg_purge_clean_url( $source ), dg_purge_clean_url( $purge ), dg_purge_clean_text( $anchor ) ) );
		$destination_key = dg_purge_clean_url( $destination );
		if ( isset( $mappings[ $key ] ) && $mappings[ $key ] !== $destination_key ) {
			++$conflicts;
			continue;
		}
		$mappings[ $key ] = $destination_key;
		$items[ $source ][ $key . '|' . $destination_key ] = compact( 'purge', 'anchor', 'destination' );
	}

	fclose( $handle );
	return $items;
}

function dg_purge_read_posts_csv( $file, &$invalid ) {
	$handle = fopen( $file, 'r' );
	$rows = array();
	$line = 0;
	$invalid = 0;

	while ( false !== ( $columns = fgetcsv( $handle ) ) ) {
		++$line;
		$url = trim( preg_replace( '/^\xEF\xBB\xBF/', '', $columns[0] ?? '' ) );
		$category = trim( $columns[1] ?? '' );

		if ( 1 === $line && false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			continue;
		}
		if ( '' === $url && '' === $category ) {
			continue;
		}
		if ( false === filter_var( $url, FILTER_VALIDATE_URL ) || '' === $category ) {
			++$invalid;
			continue;
		}
		$rows[ dg_purge_clean_url( $url ) ] = compact( 'url', 'category' );
	}

	fclose( $handle );
	return $rows;
}

function dg_purge_run_links( $file, $apply ) {
	$recommendations = dg_purge_read_link_csv( $file, $invalid, $conflicts );
	$stats = array(
		'source_pages' => count( $recommendations ),
		'recommendations' => array_sum( array_map( 'count', $recommendations ) ),
		'would_replace' => 0,
		'replaced' => 0,
		'already_updated' => 0,
		'not_found' => 0,
		'skipped_sources' => 0,
		'missing_anchor' => 0,
		'invalid_rows' => $invalid,
		'conflicts' => $conflicts,
		'errors' => 0,
	);
	$site_host = dg_purge_host( home_url() );

	echo "\n=== INTERNAL LINK UPDATES ===\n";
	foreach ( $recommendations as $source_url => $items ) {
		if ( dg_purge_host( $source_url ) !== $site_host ) {
			++$stats['skipped_sources'];
			echo "[SKIPPED SOURCE] Hostname mismatch | {$source_url}\n";
			continue;
		}

		$post = dg_purge_find_content( $source_url );
		if ( ! $post ) {
			++$stats['skipped_sources'];
			echo "[SKIPPED SOURCE] Not an editable post/page | {$source_url}\n";
			continue;
		}

		$content = $post->post_content;
		$changes = 0;
		foreach ( $items as $item ) {
			if ( dg_purge_missing_anchor( $item['anchor'] ) ) {
				++$stats['missing_anchor'];
				echo "[SKIPPED] Missing anchor text | {$source_url}\n";
				continue;
			}
			if ( dg_purge_host( $item['purge'] ) !== $site_host || dg_purge_host( $item['destination'] ) !== $site_host ) {
				++$stats['not_found'];
				echo "[SKIPPED] Link hostname mismatch | {$source_url}\n";
				continue;
			}

			$content = dg_purge_replace_link( $content, $item, $count, $scores );
			if ( $count > 0 ) {
				$changes += $count;
				echo "[MATCH] {$count} link(s), similarity " . implode( '%, ', $scores ) . "% | {$item['anchor']} | {$source_url}\n";
			} elseif ( false !== stripos( $content, $item['destination'] ) && false === stripos( $content, $item['purge'] ) ) {
				++$stats['already_updated'];
				echo "[ALREADY UPDATED] {$item['anchor']} | {$source_url}\n";
			} else {
				++$stats['not_found'];
				echo "[NOT FOUND] URL and anchor did not match | {$item['anchor']} | {$source_url}\n";
			}
		}

		if ( 0 === $changes ) {
			continue;
		}
		if ( ! $apply ) {
			$stats['would_replace'] += $changes;
			continue;
		}

		$result = wp_update_post( array( 'ID' => $post->ID, 'post_content' => $content ), true );
		clean_post_cache( $post->ID );
		$saved = get_post_field( 'post_content', $post->ID, 'raw' );
		if ( is_wp_error( $result ) || $saved !== $content ) {
			++$stats['errors'];
			echo "[ERROR] Failed to save/verify source | {$source_url}\n";
			continue;
		}
		$stats['replaced'] += $changes;
		echo "[UPDATED] Post ID {$post->ID}; {$changes} link(s) replaced | {$source_url}\n";
	}

	foreach ( $stats as $label => $value ) {
		echo str_pad( $label, 24 ) . ": {$value}\n";
	}
	return $stats;
}

function dg_purge_run_unpublish( $file, $apply ) {
	$rows = dg_purge_read_posts_csv( $file, $invalid );
	$stats = array(
		'total' => count( $rows ),
		'would_unpublish' => 0,
		'unpublished' => 0,
		'already_unpublished' => 0,
		'skipped' => 0,
		'invalid_rows' => $invalid,
		'errors' => 0,
	);
	$site_host = dg_purge_host( home_url() );

	echo "\n=== UNPUBLISH POSTS ===\n";
	foreach ( $rows as $row ) {
		$url = $row['url'];
		if ( dg_purge_host( $url ) !== $site_host ) {
			++$stats['skipped'];
			echo "[SKIPPED] Hostname mismatch | {$url}\n";
			continue;
		}
		$post = dg_purge_find_post( $url );
		if ( ! $post ) {
			++$stats['skipped'];
			echo "[SKIPPED] Post not found or ambiguous | {$url}\n";
			continue;
		}
		if ( ! dg_purge_categories_match( $post->ID, $row['category'] ) ) {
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
			echo "[PUBLISHED] Would unpublish | ID {$post->ID} | {$post->post_title}\n";
			continue;
		}

		$result = wp_update_post( array( 'ID' => $post->ID, 'post_status' => 'draft' ), true );
		clean_post_cache( $post->ID );
		if ( is_wp_error( $result ) || 'draft' !== get_post_status( $post->ID ) ) {
			++$stats['errors'];
			echo "[ERROR] Failed to change/verify status | ID {$post->ID} | {$url}\n";
			continue;
		}
		++$stats['unpublished'];
		echo "[SUCCESS] Changed to draft | ID {$post->ID} | {$post->post_title}\n";
	}

	foreach ( $stats as $label => $value ) {
		echo str_pad( $label, 24 ) . ": {$value}\n";
	}
	return $stats;
}

echo $apply ? "LIVE MODE\n" : "DRY RUN: nothing will be changed.\n";

try {
	$link_stats = dg_purge_run_links( $links_csv, $apply );
} catch ( Throwable $error ) {
	echo "ERROR: {$error->getMessage()}\n";
	exit( 1 );
}

if ( $link_stats['errors'] > 0 || $link_stats['conflicts'] > 0 ) {
	echo "\nUNPUBLISH PHASE STOPPED: fix link errors/conflicts first.\n";
	exit( 1 );
}

$post_stats = dg_purge_run_unpublish( $posts_csv, $apply );

echo "\n=== WORKFLOW COMPLETE ===\n";
exit( $post_stats['errors'] > 0 ? 1 : 0 );
