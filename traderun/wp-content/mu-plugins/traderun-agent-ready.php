<?php
/**
 * Plugin Name: TradeRun Agent Readiness
 * Description: Makes traderun.au easier for AI agents to read and use: llms.txt, Markdown
 *              content negotiation, Organization/WebPage JSON-LD, an MCP Server Card and a
 *              small read-only MCP endpoint, and a single <h1> on every page.
 * Version:     1.0.0
 *
 * Must-use plugin: copy this file to wp-content/mu-plugins/. No activation needed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* -------------------------------------------------------------------------
 * Business details. Fill these in (or set them in SEOPress > Social Networks >
 * Knowledge Graph / Your social accounts, which this plugin reads as a fallback).
 * Leave a value empty to omit it. Never put anything here you don't want public.
 * ---------------------------------------------------------------------- */
const TRADERUN_AR_BUSINESS = array(
	'type'        => 'Organization', // Or 'LocalBusiness' if you have a public address.
	'name'        => '',             // Defaults to the WordPress site title.
	'description' => '',             // Defaults to the WordPress tagline.
	'telephone'   => '',             // e.g. '+61 4xx xxx xxx'
	'email'       => '',             // e.g. 'hello@traderun.au'
	'address'     => array(          // Only used when filled in.
		'streetAddress'   => '',
		'addressLocality' => '',
		'addressRegion'   => '',
		'postalCode'      => '',
		'addressCountry'  => 'AU',
	),
	'areaServed'  => '',             // e.g. 'Australia'
	'sameAs'      => array(          // Social / directory profile URLs.
		// 'https://www.facebook.com/…',
		// 'https://www.linkedin.com/company/…',
	),
	'contactPage' => '',             // e.g. 'https://traderun.au/contact/'
);

const TRADERUN_AR_VERSION = '1.0.0';

/* ---------------------------------------------------------------------- */

/** Merged business details: constants first, then SEOPress Knowledge Graph, then WordPress. */
function traderun_ar_business() {
	static $biz = null;
	if ( null !== $biz ) {
		return $biz;
	}
	$biz = TRADERUN_AR_BUSINESS;
	$sp  = get_option( 'seopress_social_option_name' );
	$sp  = is_array( $sp ) ? $sp : array();

	if ( '' === $biz['name'] ) {
		$biz['name'] = ! empty( $sp['seopress_social_knowledge_name'] ) ? $sp['seopress_social_knowledge_name'] : get_bloginfo( 'name' );
	}
	if ( '' === $biz['description'] ) {
		$biz['description'] = get_bloginfo( 'description' );
	}
	if ( '' === $biz['telephone'] && ! empty( $sp['seopress_social_knowledge_phone'] ) ) {
		$biz['telephone'] = $sp['seopress_social_knowledge_phone'];
	}
	foreach ( array( 'facebook', 'twitter', 'instagram', 'youtube', 'linkedin', 'pinterest' ) as $net ) {
		$key = 'seopress_social_accounts_' . $net;
		if ( ! empty( $sp[ $key ] ) ) {
			$url = $sp[ $key ];
			if ( 'twitter' === $net && 0 !== strpos( $url, 'http' ) ) {
				$url = 'https://x.com/' . ltrim( $url, '@' );
			}
			$biz['sameAs'][] = $url;
		}
	}
	if ( ! empty( $sp['seopress_social_accounts_extra'] ) ) {
		foreach ( preg_split( '/\s+/', $sp['seopress_social_accounts_extra'] ) as $url ) {
			if ( $url ) {
				$biz['sameAs'][] = $url;
			}
		}
	}
	$biz['sameAs'] = array_values( array_unique( array_filter( array_map( 'esc_url_raw', $biz['sameAs'] ) ) ) );

	$biz['logo'] = '';
	if ( ! empty( $sp['seopress_social_knowledge_img'] ) ) {
		$biz['logo'] = $sp['seopress_social_knowledge_img'];
	} elseif ( get_theme_mod( 'custom_logo' ) ) {
		$biz['logo'] = wp_get_attachment_image_url( get_theme_mod( 'custom_logo' ), 'full' );
	} elseif ( get_site_icon_url() ) {
		$biz['logo'] = get_site_icon_url( 512 );
	}
	return $biz;
}

/* =========================================================================
 * 1. Virtual endpoints: /llms.txt, /.well-known/mcp/server-card.json, /mcp
 * ====================================================================== */

add_action( 'parse_request', 'traderun_ar_route', 0 );
function traderun_ar_route() {
	$path = wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/', PHP_URL_PATH );
	$path = '/' . trim( (string) $path, '/' );

	switch ( $path ) {
		case '/llms.txt':
			traderun_ar_send( 'text/plain; charset=utf-8', traderun_ar_llms_txt() );
		case '/.well-known/mcp/server-card.json':
		case '/.well-known/mcp.json':
			header( 'Access-Control-Allow-Origin: *' );
			traderun_ar_send( 'application/json; charset=utf-8', wp_json_encode( traderun_ar_server_card(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		case '/mcp':
			traderun_ar_mcp();
	}
}

function traderun_ar_send( $type, $body, $status = 200 ) {
	do_action( 'litespeed_control_set_nocache', 'traderun agent endpoint' );
	status_header( $status );
	header( 'Content-Type: ' . $type );
	header( 'X-Robots-Tag: noindex' );
	header( 'Cache-Control: public, max-age=3600' );
	echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- plain text / JSON / Markdown body.
	exit;
}

/** Published pages and recent posts, used by llms.txt and the MCP tools. */
function traderun_ar_key_content() {
	$front = (int) get_option( 'page_on_front' );
	$pages = get_pages(
		array(
			'post_status' => 'publish',
			'sort_column' => 'menu_order,post_title',
			'exclude'     => array_filter( array( $front, (int) get_option( 'page_for_posts' ) ) ),
		)
	);
	$posts = get_posts(
		array(
			'post_type'   => 'post',
			'post_status' => 'publish',
			'numberposts' => 25,
		)
	);
	return array(
		'pages' => array_filter(
			$pages,
			function ( $p ) {
				return '' === $p->post_password;
			}
		),
		'posts' => $posts,
	);
}

function traderun_ar_excerpt( $post, $words = 30 ) {
	$text = has_excerpt( $post ) ? $post->post_excerpt : $post->post_content;
	$text = wp_strip_all_tags( strip_shortcodes( $text ), true );
	return wp_trim_words( $text, $words, '…' );
}

function traderun_ar_llms_txt() {
	$biz  = traderun_ar_business();
	$home = home_url( '/' );
	$out  = '# ' . $biz['name'] . "\n\n";
	if ( $biz['description'] ) {
		$out .= '> ' . $biz['description'] . "\n\n";
	}
	$facts = array();
	$facts[] = 'Website: ' . $home;
	if ( $biz['telephone'] ) {
		$facts[] = 'Phone: ' . $biz['telephone'];
	}
	if ( $biz['email'] ) {
		$facts[] = 'Email: ' . $biz['email'];
	}
	if ( $biz['areaServed'] ) {
		$facts[] = 'Area served: ' . $biz['areaServed'];
	}
	$out .= '- ' . implode( "\n- ", $facts ) . "\n";
	$out .= "- Every page is available as Markdown: request it with the header `Accept: text/markdown`.\n";
	$out .= '- MCP server (read-only): ' . home_url( '/mcp' ) . ' — card at ' . home_url( '/.well-known/mcp/server-card.json' ) . "\n\n";

	$c = traderun_ar_key_content();
	$out .= "## Pages\n\n";
	$out .= '- [Home](' . $home . ')' . ( $biz['description'] ? ': ' . $biz['description'] : '' ) . "\n";
	foreach ( $c['pages'] as $p ) {
		$ex   = traderun_ar_excerpt( $p, 20 );
		$out .= '- [' . get_the_title( $p ) . '](' . get_permalink( $p ) . ')' . ( $ex ? ': ' . $ex : '' ) . "\n";
	}
	if ( $c['posts'] ) {
		$out .= "\n## Articles\n\n";
		foreach ( $c['posts'] as $p ) {
			$ex   = traderun_ar_excerpt( $p, 20 );
			$out .= '- [' . get_the_title( $p ) . '](' . get_permalink( $p ) . ')' . ( $ex ? ': ' . $ex : '' ) . "\n";
		}
	}
	$out .= "\n## Optional\n\n";
	$out .= '- [Sitemap](' . home_url( '/sitemaps.xml' ) . ")\n";
	$out .= '- [WordPress REST API](' . home_url( '/wp-json/' ) . ")\n";
	return $out;
}

function traderun_ar_server_card() {
	$biz      = traderun_ar_business();
	$endpoint = home_url( '/mcp' );
	return array(
		'$schema'         => 'https://static.modelcontextprotocol.io/schemas/mcp-server-card/v1.json',
		'version'         => '1.0',
		'protocolVersion' => '2025-06-18',
		'name'            => 'au.traderun/site',
		'title'           => $biz['name'] . ' website',
		'description'     => 'Read-only access to ' . $biz['name'] . ' business details and website content.',
		'serverInfo'      => array(
			'name'    => 'traderun-site',
			'title'   => $biz['name'] . ' website',
			'version' => TRADERUN_AR_VERSION,
		),
		'websiteUrl'      => home_url( '/' ),
		'endpoint'        => $endpoint,
		'transport'       => array(
			'type'     => 'streamable-http',
			'endpoint' => $endpoint,
		),
		'remotes'         => array(
			array(
				'type' => 'streamable-http',
				'url'  => $endpoint,
			),
		),
		'capabilities'    => array(
			'tools' => array( 'listChanged' => false ),
		),
		'authentication'  => array( 'required' => false ),
		'tools'           => array_map(
			function ( $t ) {
				return array(
					'name'        => $t['name'],
					'description' => $t['description'],
				);
			},
			traderun_ar_mcp_tools()
		),
	);
}

/* =========================================================================
 * 2. Minimal read-only MCP server (Streamable HTTP, JSON responses only).
 * ====================================================================== */

function traderun_ar_mcp_tools() {
	return array(
		array(
			'name'        => 'get_business_info',
			'description' => 'Business name, description, contact details and profile links.',
			'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ),
			'annotations' => array( 'readOnlyHint' => true ),
		),
		array(
			'name'        => 'list_pages',
			'description' => 'List the published pages and recent articles on the website.',
			'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ),
			'annotations' => array( 'readOnlyHint' => true ),
		),
		array(
			'name'        => 'search_site',
			'description' => 'Search the website\'s pages and articles. Returns titles, URLs and excerpts.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array( 'query' => array( 'type' => 'string', 'description' => 'Search words' ) ),
				'required'   => array( 'query' ),
			),
			'annotations' => array( 'readOnlyHint' => true ),
		),
		array(
			'name'        => 'get_page',
			'description' => 'Get one page or article of the website as Markdown, by its URL.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array( 'url' => array( 'type' => 'string', 'description' => 'Full URL on this website' ) ),
				'required'   => array( 'url' ),
			),
			'annotations' => array( 'readOnlyHint' => true ),
		),
	);
}

function traderun_ar_mcp() {
	do_action( 'litespeed_control_set_nocache', 'traderun mcp' );
	header( 'Access-Control-Allow-Origin: *' );
	header( 'Access-Control-Allow-Headers: Content-Type, Accept, Mcp-Session-Id, Mcp-Protocol-Version' );
	header( 'Access-Control-Allow-Methods: POST, OPTIONS' );
	header( 'Cache-Control: no-store' );

	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
	if ( 'OPTIONS' === $method ) {
		status_header( 204 );
		exit;
	}
	if ( 'POST' !== $method ) {
		// No server-initiated SSE stream on this server.
		header( 'Allow: POST, OPTIONS' );
		traderun_ar_send( 'application/json', wp_json_encode( array( 'error' => 'Use POST with a JSON-RPC message. See /.well-known/mcp/server-card.json' ) ), 405 );
	}

	$raw = file_get_contents( 'php://input' );
	$msg = json_decode( (string) $raw, true );
	if ( ! is_array( $msg ) ) {
		traderun_ar_json( traderun_ar_rpc_error( null, -32700, 'Parse error' ), 400 );
	}

	$batch     = isset( $msg[0] );
	$messages  = $batch ? $msg : array( $msg );
	$responses = array();
	foreach ( $messages as $m ) {
		$r = traderun_ar_rpc( is_array( $m ) ? $m : array() );
		if ( null !== $r ) {
			$responses[] = $r;
		}
	}
	if ( ! $responses ) {
		status_header( 202 ); // Only notifications / responses were sent.
		exit;
	}
	traderun_ar_json( $batch ? $responses : $responses[0] );
}

function traderun_ar_json( $data, $status = 200 ) {
	status_header( $status );
	header( 'Content-Type: application/json; charset=utf-8' );
	echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	exit;
}

function traderun_ar_rpc_error( $id, $code, $message ) {
	return array(
		'jsonrpc' => '2.0',
		'id'      => $id,
		'error'   => array( 'code' => $code, 'message' => $message ),
	);
}

/** Handle one JSON-RPC message. Returns null for notifications. */
function traderun_ar_rpc( array $m ) {
	if ( ! isset( $m['method'] ) ) {
		return null; // A response from the client; nothing to do.
	}
	if ( ! array_key_exists( 'id', $m ) ) {
		return null; // Notification, e.g. notifications/initialized.
	}
	$id     = $m['id'];
	$params = isset( $m['params'] ) && is_array( $m['params'] ) ? $m['params'] : array();
	$ok     = function ( $result ) use ( $id ) {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result );
	};

	switch ( $m['method'] ) {
		case 'initialize':
			$biz       = traderun_ar_business();
			$requested = isset( $params['protocolVersion'] ) ? $params['protocolVersion'] : '';
			$supported = array( '2025-06-18', '2025-03-26', '2024-11-05' );
			return $ok(
				array(
					'protocolVersion' => in_array( $requested, $supported, true ) ? $requested : $supported[0],
					'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
					'serverInfo'      => array(
						'name'    => 'traderun-site',
						'title'   => $biz['name'] . ' website',
						'version' => TRADERUN_AR_VERSION,
					),
					'instructions'    => 'Read-only tools for ' . $biz['name'] . '. Use get_business_info for contact details, search_site or list_pages to find content, and get_page to read a page as Markdown.',
				)
			);
		case 'ping':
			return $ok( new stdClass() );
		case 'tools/list':
			return $ok( array( 'tools' => traderun_ar_mcp_tools() ) );
		case 'tools/call':
			$name = isset( $params['name'] ) ? $params['name'] : '';
			$args = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
			$text = traderun_ar_call_tool( $name, $args );
			if ( null === $text ) {
				return traderun_ar_rpc_error( $id, -32602, 'Unknown tool: ' . $name );
			}
			$is_error = is_wp_error( $text );
			return $ok(
				array(
					'content' => array(
						array(
							'type' => 'text',
							'text' => $is_error ? $text->get_error_message() : $text,
						),
					),
					'isError' => $is_error,
				)
			);
		default:
			return traderun_ar_rpc_error( $id, -32601, 'Method not found' );
	}
}

function traderun_ar_call_tool( $name, array $args ) {
	switch ( $name ) {
		case 'get_business_info':
			$biz = traderun_ar_business();
			unset( $biz['type'] );
			$biz['url'] = home_url( '/' );
			return wp_json_encode( array_filter( $biz ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		case 'list_pages':
			return traderun_ar_llms_txt();

		case 'search_site':
			$q = isset( $args['query'] ) ? sanitize_text_field( (string) $args['query'] ) : '';
			if ( '' === $q ) {
				return new WP_Error( 'bad_args', 'query is required' );
			}
			$found = get_posts(
				array(
					's'           => $q,
					'post_type'   => array( 'page', 'post' ),
					'post_status' => 'publish',
					'has_password' => false,
					'numberposts' => 10,
				)
			);
			if ( ! $found ) {
				return 'No results for "' . $q . '".';
			}
			$lines = array();
			foreach ( $found as $p ) {
				$lines[] = '- [' . get_the_title( $p ) . '](' . get_permalink( $p ) . '): ' . traderun_ar_excerpt( $p, 40 );
			}
			return implode( "\n", $lines );

		case 'get_page':
			$url = isset( $args['url'] ) ? esc_url_raw( (string) $args['url'] ) : '';
			$id  = $url ? url_to_postid( $url ) : 0;
			if ( ! $id && $url && untrailingslashit( $url ) === untrailingslashit( home_url() ) ) {
				$id = (int) get_option( 'page_on_front' );
			}
			$post = $id ? get_post( $id ) : null;
			if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
				return new WP_Error( 'not_found', 'No published page at that URL.' );
			}
			return traderun_ar_post_markdown( $post );
	}
	return null;
}

/* =========================================================================
 * 3. Markdown content negotiation (Accept: text/markdown)
 * ====================================================================== */

function traderun_ar_wants_markdown() {
	$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? strtolower( $_SERVER['HTTP_ACCEPT'] ) : '';
	if ( false === strpos( $accept, 'text/markdown' ) && false === strpos( $accept, 'text/x-markdown' ) ) {
		return false;
	}
	// Respect q-values: serve Markdown unless HTML is explicitly preferred.
	$q = function ( $type ) use ( $accept ) {
		if ( preg_match( '#(?:^|,)\s*' . preg_quote( $type, '#' ) . '\s*(;[^,]*)?#', $accept, $mm ) ) {
			return isset( $mm[1] ) && preg_match( '/q\s*=\s*([0-9.]+)/', $mm[1], $qq ) ? (float) $qq[1] : 1.0;
		}
		return 0.0;
	};
	return max( $q( 'text/markdown' ), $q( 'text/x-markdown' ) ) >= $q( 'text/html' );
}

add_action( 'template_redirect', 'traderun_ar_markdown_response', 0 );
function traderun_ar_markdown_response() {
	header( 'Vary: Accept', false );
	if ( ! traderun_ar_wants_markdown() || is_feed() || is_admin() ) {
		return;
	}
	if ( is_singular() ) {
		$post = get_queried_object();
		if ( post_password_required( $post ) ) {
			return;
		}
		$md = traderun_ar_post_markdown( $post );
	} elseif ( is_front_page() || is_home() ) {
		$md = traderun_ar_llms_txt();
	} elseif ( is_404() ) {
		return;
	} else {
		$md = '# ' . wp_strip_all_tags( get_the_archive_title() ) . "\n\n";
		global $wp_query;
		foreach ( $wp_query->posts as $p ) {
			$md .= '- [' . get_the_title( $p ) . '](' . get_permalink( $p ) . '): ' . traderun_ar_excerpt( $p ) . "\n";
		}
	}
	header( 'Link: <' . esc_url_raw( traderun_ar_current_url() ) . '>; rel="canonical"', false );
	header( 'X-Markdown-Tokens: ' . (int) ceil( strlen( $md ) / 4 ) );
	do_action( 'litespeed_control_set_nocache', 'markdown variant' );
	status_header( 200 );
	header( 'Content-Type: text/markdown; charset=utf-8' );
	header( 'Cache-Control: no-cache' );
	echo $md; // phpcs:ignore
	exit;
}

function traderun_ar_current_url() {
	if ( is_singular() ) {
		return get_permalink( get_queried_object() );
	}
	return home_url( add_query_arg( array() ) );
}

/** Rendered post content (Elementor included) as Markdown, with a single H1. */
function traderun_ar_post_markdown( $post ) {
	$post = get_post( $post );
	setup_postdata( $GLOBALS['post'] = $post ); // phpcs:ignore
	$html = '';
	if ( class_exists( '\Elementor\Plugin' ) && \Elementor\Plugin::$instance->documents->get( $post->ID ) && \Elementor\Plugin::$instance->documents->get( $post->ID )->is_built_with_elementor() ) {
		$html = \Elementor\Plugin::$instance->frontend->get_builder_content_for_display( $post->ID );
	}
	if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
		$html = apply_filters( 'the_content', $post->post_content ); // phpcs:ignore
	}
	wp_reset_postdata();

	$title = (int) get_option( 'page_on_front' ) === $post->ID ? traderun_ar_business()['name'] : get_the_title( $post );
	$body  = traderun_ar_html_to_markdown( $html );
	// The page title is the only H1; demote any H1 inside the body.
	$body = preg_replace( '/^# /m', '## ', $body );

	$meta = 'URL: ' . get_permalink( $post ) . "\n";
	if ( 'post' === $post->post_type ) {
		$meta .= 'Published: ' . get_the_date( 'Y-m-d', $post ) . "\n";
	}
	$meta .= 'Updated: ' . get_the_modified_date( 'Y-m-d', $post ) . "\n";
	return '# ' . wp_strip_all_tags( $title ) . "\n\n" . $meta . "\n" . trim( $body ) . "\n";
}

/** Small, dependency-free HTML to Markdown converter. */
function traderun_ar_html_to_markdown( $html ) {
	if ( '' === trim( (string) $html ) ) {
		return '';
	}
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?><div id="traderun-md-root">' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
	libxml_clear_errors();
	$root = $doc->getElementById( 'traderun-md-root' );
	$md   = $root ? traderun_ar_md_children( $root ) : '';
	$md   = preg_replace( "/[ \t]+\n/", "\n", $md );
	$md   = preg_replace( "/\n{3,}/", "\n\n", $md );
	return trim( $md );
}

function traderun_ar_md_children( DOMNode $node, $ctx = array() ) {
	$out = '';
	foreach ( $node->childNodes as $child ) {
		$out .= traderun_ar_md_node( $child, $ctx );
	}
	return $out;
}

function traderun_ar_md_inline( $s ) {
	return trim( preg_replace( '/\s+/u', ' ', $s ) );
}

function traderun_ar_md_node( DOMNode $n, $ctx ) {
	if ( XML_TEXT_NODE === $n->nodeType ) {
		return isset( $ctx['pre'] ) ? $n->nodeValue : preg_replace( '/\s+/u', ' ', $n->nodeValue );
	}
	if ( XML_ELEMENT_NODE !== $n->nodeType ) {
		return '';
	}
	$tag = strtolower( $n->nodeName );
	switch ( $tag ) {
		case 'script':
		case 'style':
		case 'noscript':
		case 'svg':
		case 'iframe':
		case 'form':
		case 'button':
		case 'select':
		case 'input':
		case 'textarea':
		case 'nav':
		case 'template':
			return '';
		case 'h1':
		case 'h2':
		case 'h3':
		case 'h4':
		case 'h5':
		case 'h6':
			$t = traderun_ar_md_inline( traderun_ar_md_children( $n, $ctx ) );
			return '' === $t ? '' : "\n\n" . str_repeat( '#', (int) $tag[1] ) . ' ' . $t . "\n\n";
		case 'p':
			return "\n\n" . traderun_ar_md_inline( traderun_ar_md_children( $n, $ctx ) ) . "\n\n";
		case 'br':
			return "  \n";
		case 'hr':
			return "\n\n---\n\n";
		case 'strong':
		case 'b':
			$t = traderun_ar_md_inline( traderun_ar_md_children( $n, $ctx ) );
			return '' === $t ? '' : ' **' . $t . '** ';
		case 'em':
		case 'i':
			$t = traderun_ar_md_inline( traderun_ar_md_children( $n, $ctx ) );
			return '' === $t ? '' : ' *' . $t . '* ';
		case 'code':
			return isset( $ctx['pre'] ) ? $n->textContent : '`' . $n->textContent . '`';
		case 'pre':
			return "\n\n```\n" . rtrim( traderun_ar_md_children( $n, array( 'pre' => true ) ) ) . "\n```\n\n";
		case 'blockquote':
			$t = trim( traderun_ar_md_children( $n, $ctx ) );
			return "\n\n> " . str_replace( "\n", "\n> ", $t ) . "\n\n";
		case 'a':
			$t    = traderun_ar_md_inline( traderun_ar_md_children( $n, $ctx ) );
			$href = $n instanceof DOMElement ? trim( $n->getAttribute( 'href' ) ) : '';
			if ( '' === $t ) {
				return '';
			}
			if ( '' === $href || '#' === $href[0] || 0 === stripos( $href, 'javascript:' ) ) {
				return $t;
			}
			return ' [' . $t . '](' . esc_url_raw( $href, array( 'http', 'https', 'mailto', 'tel' ) ) . ') ';
		case 'img':
			$alt = $n instanceof DOMElement ? trim( $n->getAttribute( 'alt' ) ) : '';
			$src = $n instanceof DOMElement ? trim( $n->getAttribute( 'src' ) ) : '';
			return ( '' === $alt || '' === $src || 0 === strpos( $src, 'data:' ) ) ? '' : ' ![' . $alt . '](' . $src . ') ';
		case 'ul':
		case 'ol':
			$out   = "\n\n";
			$i     = 1;
			$depth = isset( $ctx['depth'] ) ? $ctx['depth'] + 1 : 0;
			foreach ( $n->childNodes as $li ) {
				if ( 'li' !== strtolower( $li->nodeName ) ) {
					continue;
				}
				$t = trim( traderun_ar_md_children( $li, array_merge( $ctx, array( 'depth' => $depth ) ) ) );
				$t = preg_replace( "/\n{2,}/", "\n", $t );
				if ( '' === $t ) {
					continue;
				}
				$bullet = 'ol' === $tag ? ( $i++ ) . '. ' : '- ';
				$out   .= str_repeat( '  ', $depth ) . $bullet . str_replace( "\n", "\n" . str_repeat( '  ', $depth + 1 ), $t ) . "\n";
			}
			return $out . "\n";
		case 'table':
			$rows = array();
			foreach ( $n->getElementsByTagName( 'tr' ) as $tr ) {
				$cells = array();
				foreach ( $tr->childNodes as $cell ) {
					if ( in_array( strtolower( $cell->nodeName ), array( 'td', 'th' ), true ) ) {
						$cells[] = str_replace( '|', '\|', traderun_ar_md_inline( traderun_ar_md_children( $cell, $ctx ) ) );
					}
				}
				if ( $cells ) {
					$rows[] = '| ' . implode( ' | ', $cells ) . ' |';
				}
			}
			if ( ! $rows ) {
				return '';
			}
			$cols = substr_count( $rows[0], ' | ' ) + 1;
			array_splice( $rows, 1, 0, '|' . str_repeat( ' --- |', $cols ) );
			return "\n\n" . implode( "\n", $rows ) . "\n\n";
		default:
			$inner = traderun_ar_md_children( $n, $ctx );
			$block = array( 'div', 'section', 'article', 'header', 'footer', 'main', 'aside', 'figure', 'figcaption', 'li', 'dl', 'dt', 'dd' );
			return in_array( $tag, $block, true ) ? "\n" . $inner . "\n" : $inner;
	}
}

/* =========================================================================
 * 4. <head>: JSON-LD (Organization + WebPage + Service/BlogPosting), Markdown alternate link
 * ====================================================================== */

add_action( 'wp_head', 'traderun_ar_head', 30 );
function traderun_ar_head() {
	if ( is_404() || is_search() ) {
		return;
	}
	$biz    = traderun_ar_business();
	$home   = home_url( '/' );
	$org_id = $home . '#organization';
	$url    = traderun_ar_current_url();

	echo '<link rel="alternate" type="text/markdown" href="' . esc_url( $url ) . '" title="Markdown (send Accept: text/markdown)">' . "\n";
	echo '<link rel="help" type="text/plain" href="' . esc_url( home_url( '/llms.txt' ) ) . '" title="llms.txt">' . "\n";

	$org = array(
		'@type'       => $biz['type'],
		'@id'         => $org_id,
		'name'        => $biz['name'],
		'url'         => $home,
		'description' => $biz['description'],
		'logo'        => $biz['logo'] ? array( '@type' => 'ImageObject', 'url' => $biz['logo'] ) : null,
		'image'       => $biz['logo'] ? $biz['logo'] : null,
		'telephone'   => $biz['telephone'],
		'email'       => $biz['email'],
		'areaServed'  => $biz['areaServed'],
		'sameAs'      => $biz['sameAs'],
	);
	$addr = array_filter( $biz['address'] );
	if ( count( $addr ) > 1 ) {
		$org['address'] = array_merge( array( '@type' => 'PostalAddress' ), $addr );
	}
	if ( $biz['telephone'] || $biz['email'] || $biz['contactPage'] ) {
		$org['contactPoint'] = array_filter(
			array(
				'@type'             => 'ContactPoint',
				'contactType'       => 'customer service',
				'telephone'         => $biz['telephone'],
				'email'             => $biz['email'],
				'url'               => $biz['contactPage'],
				'areaServed'        => 'AU',
				'availableLanguage' => 'English',
			)
		);
	}

	$page_type = 'WebPage';
	if ( is_front_page() ) {
		$page_type = array( 'WebPage', 'AboutPage' );
	} elseif ( is_home() || is_archive() ) {
		$page_type = 'CollectionPage';
	} elseif ( $biz['contactPage'] && untrailingslashit( $url ) === untrailingslashit( $biz['contactPage'] ) ) {
		$page_type = 'ContactPage';
	}
	$page = array(
		'@type'      => $page_type,
		'@id'        => $url . '#webpage',
		'url'        => $url,
		'name'       => wp_get_document_title(),
		'isPartOf'   => array( '@type' => 'WebSite', '@id' => $home . '#website', 'url' => $home, 'name' => $biz['name'], 'publisher' => array( '@id' => $org_id ) ),
		'publisher'  => array( '@id' => $org_id ),
		'inLanguage' => get_bloginfo( 'language' ),
	);
	if ( is_front_page() ) {
		$page['about'] = array( '@id' => $org_id );
	}
	$graph = array( $org, $page );

	if ( is_singular() ) {
		$post                  = get_queried_object();
		$page['datePublished'] = get_the_date( DATE_W3C, $post );
		$page['dateModified']  = get_the_modified_date( DATE_W3C, $post );
		$graph[1]              = $page;
		if ( 'post' === $post->post_type ) {
			$graph[] = array(
				'@type'            => 'BlogPosting',
				'@id'              => $url . '#article',
				'headline'         => wp_strip_all_tags( get_the_title( $post ) ),
				'url'              => $url,
				'mainEntityOfPage' => array( '@id' => $url . '#webpage' ),
				'datePublished'    => get_the_date( DATE_W3C, $post ),
				'dateModified'     => get_the_modified_date( DATE_W3C, $post ),
				'author'           => array( '@type' => 'Person', 'name' => get_the_author_meta( 'display_name', $post->post_author ) ),
				'publisher'        => array( '@id' => $org_id ),
				'image'            => get_the_post_thumbnail_url( $post, 'full' ) ? get_the_post_thumbnail_url( $post, 'full' ) : null,
				'description'      => traderun_ar_excerpt( $post, 40 ),
			);
		}
	}
	if ( is_front_page() ) {
		// Describe what the business offers, using its own description.
		$graph[] = array(
			'@type'       => 'Service',
			'@id'         => $home . '#service',
			'name'        => $biz['name'],
			'description' => $biz['description'],
			'provider'    => array( '@id' => $org_id ),
			'areaServed'  => $biz['areaServed'] ? $biz['areaServed'] : 'AU',
			'url'         => $home,
		);
	}

	$graph = array_map( 'traderun_ar_prune', $graph );
	echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@graph' => $graph ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
}

function traderun_ar_prune( $a ) {
	foreach ( $a as $k => $v ) {
		if ( is_array( $v ) ) {
			$v = traderun_ar_prune( $v );
		}
		if ( null === $v || '' === $v || array() === $v ) {
			unset( $a[ $k ] );
		} else {
			$a[ $k ] = $v;
		}
	}
	return $a;
}

/* =========================================================================
 * 5. Contact links in the footer (machine-readable tel:/mailto:)
 * ====================================================================== */

add_action( 'wp_footer', 'traderun_ar_footer_contact', 5 );
function traderun_ar_footer_contact() {
	$biz = traderun_ar_business();
	if ( ! $biz['telephone'] && ! $biz['email'] ) {
		return;
	}
	$parts = array();
	if ( $biz['telephone'] ) {
		$parts[] = '<a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $biz['telephone'] ) ) . '">' . esc_html( $biz['telephone'] ) . '</a>';
	}
	if ( $biz['email'] ) {
		$parts[] = '<a href="mailto:' . esc_attr( antispambot( $biz['email'] ) ) . '">' . esc_html( antispambot( $biz['email'] ) ) . '</a>';
	}
	echo '<address class="traderun-contact" style="text-align:center;font-style:normal;padding:1rem;font-size:0.9rem">' . esc_html( $biz['name'] ) . ' &middot; ' . implode( ' &middot; ', $parts ) . "</address>\n"; // phpcs:ignore
}

/* =========================================================================
 * 6. Exactly one <h1> per page.
 *    If a page has no <h1> (common with Elementor), the first heading is promoted.
 *    Better long-term fix: in Elementor set the hero heading's "HTML Tag" to H1.
 * ====================================================================== */

add_action( 'template_redirect', 'traderun_ar_h1_buffer', 99 );
function traderun_ar_h1_buffer() {
	if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || isset( $_GET['elementor-preview'] ) ) { // phpcs:ignore
		return;
	}
	ob_start( 'traderun_ar_fix_h1' );
}

function traderun_ar_fix_h1( $html ) {
	if ( false === stripos( $html, '<body' ) || preg_match( '/<h1[\s>]/i', $html ) ) {
		return $html;
	}
	$body_at = stripos( $html, '<body' );
	if ( ! preg_match( '/<(h[2-6])(\s[^>]*)?>(.*?)<\/\1>/is', $html, $m, PREG_OFFSET_CAPTURE, $body_at ) ) {
		return $html;
	}
	$attrs = isset( $m[2][0] ) ? $m[2][0] : '';
	// Keep the original size: Elementor styles headings by class, and the marker class lets the theme override if needed.
	if ( preg_match( '/class\s*=\s*"([^"]*)"/i', $attrs ) ) {
		$attrs = preg_replace( '/class\s*=\s*"([^"]*)"/i', 'class="$1 traderun-promoted-h1"', $attrs, 1 );
	} else {
		$attrs .= ' class="traderun-promoted-h1"';
	}
	$new = '<h1' . $attrs . '>' . $m[3][0] . '</h1>';
	return substr_replace( $html, $new, $m[0][1], strlen( $m[0][0] ) );
}

/* =========================================================================
 * 7. Sitemap freshness: the homepage output changed with this plugin, so record
 *    that once by bumping its modified date (SEOPress uses it for <lastmod>).
 * ====================================================================== */

add_action( 'init', 'traderun_ar_touch_front_page', 20 );
function traderun_ar_touch_front_page() {
	if ( get_option( 'traderun_ar_touched' ) === TRADERUN_AR_VERSION ) {
		return;
	}
	update_option( 'traderun_ar_touched', TRADERUN_AR_VERSION, false );
	$front = (int) get_option( 'page_on_front' );
	if ( $front ) {
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			),
			array( 'ID' => $front )
		);
		clean_post_cache( $front );
	}
	do_action( 'litespeed_purge_all' );
}
