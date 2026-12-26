<?php
/**
 * Build languages/checkflow.pot from the plugin source.
 *
 * Run with: php bin/make-pot.php
 *
 * The plugin is not on WordPress.org, where a .pot is generated for you, so
 * shipping one keeps translators (and Poedit) working from the same strings the
 * code uses. Only calls whose text domain is `checkflow` are collected.
 *
 * @package Checkflow
 */

// phpcs:disable -- CLI translation template builder, not shipped with the plugin.

$root = dirname( __DIR__ );
$version = '0.5.0';

if ( preg_match( '/Version:\s*([0-9.]+)/', (string) file_get_contents( $root . '/checkflow.php' ), $m ) ) {
	$version = $m[1];
}

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS )
);

$pattern = '/(?:esc_html__|esc_attr__|esc_html_e|esc_attr_e|__|_e|_x|_n|_nx)\s*\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1\s*,\s*([\'"])checkflow\3/s';

$entries = array();
foreach ( $iterator as $file ) {
	$path = $file->getPathname();
	if ( 'php' !== strtolower( $file->getExtension() ) || false !== strpos( $path, '/bin/' ) ) {
		continue;
	}
	$relative = str_replace( '\\', '/', substr( $path, strlen( $root ) + 1 ) );
	if ( 0 === strpos( $relative, 'vendor/' ) ) {
		continue;
	}
	$source = (string) file_get_contents( $path );
	if ( ! preg_match_all( $pattern, $source, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
		continue;
	}
	foreach ( $matches as $match ) {
		$text = stripcslashes( $match[2][0] );
		if ( '' === trim( $text ) ) {
			continue;
		}
		if ( ! isset( $entries[ $text ] ) ) {
			$entries[ $text ] = array();
		}
		$line = substr_count( substr( $source, 0, (int) $match[0][1] ), "\n" ) + 1;
		$entries[ $text ][] = $relative . ':' . $line;
	}
}

ksort( $entries, SORT_STRING );

$out  = "# Copyright (C) 2026 Virtualwave\n";
$out .= "# This file is distributed under the GPL-2.0-or-later license.\n";
$out .= "msgid \"\"\n";
$out .= "msgstr \"\"\n";
$out .= "\"Project-Id-Version: Checkflow $version\\n\"\n";
$out .= "\"Report-Msgid-Bugs-To: https://virtualwave.dev/checkflow\\n\"\n";
$out .= "\"MIME-Version: 1.0\\n\"\n";
$out .= "\"Content-Type: text/plain; charset=UTF-8\\n\"\n";
$out .= "\"Content-Transfer-Encoding: 8bit\\n\"\n";
$out .= "\"X-Domain: checkflow\\n\"\n";

foreach ( $entries as $text => $places ) {
	$out .= "\n";
	foreach ( array_slice( array_unique( $places ), 0, 6 ) as $place ) {
		$out .= '#: ' . $place . "\n";
	}
	$escaped = str_replace( array( '\\', '"', "\n", "\t" ), array( '\\\\', '\\"', '\\n', '\\t' ), $text );
	$out     .= 'msgid "' . $escaped . "\"\n";
	$out     .= "msgstr \"\"\n";
}

$target = $root . '/languages/checkflow.pot';
@mkdir( dirname( $target ), 0777, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
file_put_contents( $target, $out );

echo 'Wrote ' . count( $entries ) . " strings to languages/checkflow.pot\n";
