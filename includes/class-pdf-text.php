<?php
/**
 * Arabic/Persian shaping and bidirectional ordering for PDF text.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns logical Arabic text into presentation forms and visual order.
 *
 * tFPDF draws glyphs strictly left to right and has no OpenType support, so a
 * font's isolated letters would print as a broken, reversed word. The invoice
 * shapes each letter into its contextual form (isolated, final, initial,
 * medial), joins lam with a following alef, then reorders the runs of a line
 * so right-to-left text reads correctly while numbers and Latin words keep
 * their own order.
 */
class Checkflow_PDF_Text {

	/**
	 * Letter shapes: base codepoint => isolated, final, initial, medial
	 * presentation forms. A zero means the form does not exist, which is how
	 * right-joining letters (alef, dal, reh, ...) and hamza are marked.
	 *
	 * @var array|null
	 */
	protected static $forms = null;

	/**
	 * Lam-alef ligatures: alef codepoint => isolated, final.
	 *
	 * @var array
	 */
	protected static $ligatures = array(
		0x0622 => array( 0xFEF5, 0xFEF6 ),
		0x0623 => array( 0xFEF7, 0xFEF8 ),
		0x0625 => array( 0xFEF9, 0xFEFA ),
		0x0627 => array( 0xFEFB, 0xFEFC ),
	);

	/**
	 * Presentation forms per Arabic letter.
	 *
	 * @return array
	 */
	public static function forms() {
		if ( null !== self::$forms ) {
			return self::$forms;
		}
		self::$forms = array(
			0x0621 => array( 0xFE80, 0, 0, 0 ),          // hamza.
			0x0622 => array( 0xFE81, 0xFE82, 0, 0 ),      // alef with madda.
			0x0623 => array( 0xFE83, 0xFE84, 0, 0 ),      // alef with hamza above.
			0x0624 => array( 0xFE85, 0xFE86, 0, 0 ),      // waw with hamza.
			0x0625 => array( 0xFE87, 0xFE88, 0, 0 ),      // alef with hamza below.
			0x0626 => array( 0xFE89, 0xFE8A, 0xFE8B, 0xFE8C ),
			0x0627 => array( 0xFE8D, 0xFE8E, 0, 0 ),      // alef.
			0x0628 => array( 0xFE8F, 0xFE90, 0xFE91, 0xFE92 ),
			0x0629 => array( 0xFE93, 0xFE94, 0, 0 ),      // teh marbuta.
			0x062A => array( 0xFE95, 0xFE96, 0xFE97, 0xFE98 ),
			0x062B => array( 0xFE99, 0xFE9A, 0xFE9B, 0xFE9C ),
			0x062C => array( 0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0 ),
			0x062D => array( 0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4 ),
			0x062E => array( 0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8 ),
			0x062F => array( 0xFEA9, 0xFEAA, 0, 0 ),      // dal.
			0x0630 => array( 0xFEAB, 0xFEAC, 0, 0 ),      // thal.
			0x0631 => array( 0xFEAD, 0xFEAE, 0, 0 ),      // reh.
			0x0632 => array( 0xFEAF, 0xFEB0, 0, 0 ),      // zain.
			0x0633 => array( 0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4 ),
			0x0634 => array( 0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8 ),
			0x0635 => array( 0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC ),
			0x0636 => array( 0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0 ),
			0x0637 => array( 0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4 ),
			0x0638 => array( 0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8 ),
			0x0639 => array( 0xFEC9, 0xFECA, 0xFECB, 0xFECC ),
			0x063A => array( 0xFECD, 0xFECE, 0xFECF, 0xFED0 ),
			0x0640 => array( 0x0640, 0x0640, 0x0640, 0x0640 ), // tatweel joins both ways.
			0x0641 => array( 0xFED1, 0xFED2, 0xFED3, 0xFED4 ),
			0x0642 => array( 0xFED5, 0xFED6, 0xFED7, 0xFED8 ),
			0x0643 => array( 0xFED9, 0xFEDA, 0xFEDB, 0xFEDC ),
			0x0644 => array( 0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0 ),
			0x0645 => array( 0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4 ),
			0x0646 => array( 0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8 ),
			0x0647 => array( 0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC ),
			0x0648 => array( 0xFEED, 0xFEEE, 0, 0 ),      // waw.
			0x0649 => array( 0xFEEF, 0xFEF0, 0, 0 ),      // alef maksura.
			0x064A => array( 0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4 ),
			0x067E => array( 0xFB56, 0xFB57, 0xFB58, 0xFB59 ), // peh (Persian).
			0x0686 => array( 0xFB7A, 0xFB7B, 0xFB7C, 0xFB7D ), // tcheh (Persian).
			0x0698 => array( 0xFB8A, 0xFB8B, 0, 0 ),      // jeh (Persian).
			0x06A9 => array( 0xFB8E, 0xFB8F, 0xFB90, 0xFB91 ), // keheh (Persian).
			0x06AF => array( 0xFB92, 0xFB93, 0xFB94, 0xFB95 ), // gaf (Persian).
			0x06C0 => array( 0xFBA4, 0xFBA5, 0, 0 ),      // heh with yeh above.
			0x06CC => array( 0xFBFC, 0xFBFD, 0xFBFE, 0xFBFF ), // farsi yeh.
		);
		return self::$forms;
	}

	/**
	 * Whether a string contains Arabic, Persian or Hebrew letters.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function is_rtl( $text ) {
		return (bool) preg_match( '/[\x{0590}-\x{05FF}\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{08A0}-\x{08FF}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', (string) $text );
	}

	/**
	 * Base direction of a string, from its first strong (letter) character.
	 *
	 * @param string $text Text.
	 * @return string "rtl" or "ltr".
	 */
	public static function direction( $text ) {
		foreach ( self::chars( $text ) as $char ) {
			$code = self::ord( $char );
			if ( self::is_number( $code ) ) {
				continue;
			}
			if ( self::is_rtl_char( $code ) ) {
				return 'rtl';
			}
			if ( self::is_latin( $code ) ) {
				return 'ltr';
			}
		}
		return 'ltr';
	}

	/**
	 * Replace Arabic letters with their contextual presentation forms.
	 *
	 * @param string $text Logical text.
	 * @return string Shaped text, still in logical order.
	 */
	public static function shape( $text ) {
		$text = self::decompose( (string) $text );
		if ( ! self::is_rtl( $text ) ) {
			return $text;
		}

		$forms    = self::forms();
		$clusters = self::cluster( $text );
		$merged   = array();
		$total    = count( $clusters );

		// Lam followed by an alef is a single ligature glyph.
		for ( $i = 0; $i < $total; $i++ ) {
			$cluster = $clusters[ $i ];
			if ( 0x0644 === $cluster['base'] && isset( $clusters[ $i + 1 ] ) && '' === $clusters[ $i + 1 ]['marks'] && isset( self::$ligatures[ $clusters[ $i + 1 ]['base'] ] ) ) {
				$cluster['ligature'] = self::$ligatures[ $clusters[ $i + 1 ]['base'] ];
				$cluster['raw']     .= $clusters[ $i + 1 ]['raw'];
				$i++;
			}
			$merged[] = $cluster;
		}

		$out   = '';
		$total = count( $merged );
		for ( $i = 0; $i < $total; $i++ ) {
			$cluster = $merged[ $i ];
			$previous = $i > 0 ? $merged[ $i - 1 ] : null;
			$next     = $i + 1 < $total ? $merged[ $i + 1 ] : null;
			$back     = null !== $previous && self::joins_forward( $previous ) && self::joins_backward( $cluster );
			$forward  = null !== $next && self::joins_forward( $cluster ) && self::joins_backward( $next );

			if ( isset( $cluster['ligature'] ) ) {
				$code = $back ? $cluster['ligature'][1] : $cluster['ligature'][0];
			} elseif ( isset( $forms[ $cluster['base'] ] ) ) {
				$shapes = $forms[ $cluster['base'] ];
				if ( $back && $forward && $shapes[3] ) {
					$code = $shapes[3];
				} elseif ( $back && $shapes[1] ) {
					$code = $shapes[1];
				} elseif ( $forward && $shapes[2] ) {
					$code = $shapes[2];
				} else {
					$code = $shapes[0];
				}
			} else {
				$code = $cluster['base'];
			}

			$out .= self::chr( $code ) . $cluster['marks'];
		}

		return $out;
	}

	/**
	 * Reorder shaped text into the visual order a PDF cell needs.
	 *
	 * @param string $text Shaped logical text.
	 * @param string $base Base direction; detected when empty.
	 * @return string
	 */
	public static function visual( $text, $base = '' ) {
		$text = (string) $text;
		if ( '' === $base ) {
			$base = self::direction( $text );
		}
		if ( 'rtl' !== $base && ! self::is_rtl( $text ) ) {
			return $text;
		}

		$clusters = self::cluster( $text );
		$total    = count( $clusters );
		$dirs     = array();

		foreach ( $clusters as $cluster ) {
			$code = $cluster['base'];
			if ( self::is_number( $code ) || self::is_latin( $code ) ) {
				// Arabic-Indic and Persian digits live in the Arabic block but
				// are written left to right, so they are numbers first.
				$dirs[] = 'ltr';
			} elseif ( self::is_rtl_char( $code ) ) {
				$dirs[] = 'rtl';
			} else {
				$dirs[] = 'neutral';
			}
		}

		// A neutral between two runs of the same direction belongs to them;
		// across directions it takes the paragraph's base direction.
		for ( $i = 0; $i < $total; $i++ ) {
			if ( 'neutral' !== $dirs[ $i ] ) {
				continue;
			}
			$start = $i;
			while ( $i + 1 < $total && 'neutral' === $dirs[ $i + 1 ] ) {
				$i++;
			}
			$before = $start > 0 ? $dirs[ $start - 1 ] : $base;
			$after  = $i + 1 < $total ? $dirs[ $i + 1 ] : $base;
			$fill   = $before === $after ? $before : $base;
			for ( $j = $start; $j <= $i; $j++ ) {
				$dirs[ $j ] = $fill;
			}
		}

		$runs = array();
		foreach ( $clusters as $index => $cluster ) {
			$dir  = $dirs[ $index ];
			$last = count( $runs ) - 1;
			if ( $last >= 0 && $runs[ $last ]['dir'] === $dir ) {
				$runs[ $last ]['raw'] .= $cluster['raw'];
			} else {
				$runs[] = array(
					'dir' => $dir,
					'raw' => $cluster['raw'],
				);
			}
		}
		if ( 'rtl' === $base ) {
			$runs = array_reverse( $runs );
		}

		$out = '';
		foreach ( $runs as $run ) {
			$out .= 'rtl' === $run['dir'] ? self::reverse( $run['raw'] ) : $run['raw'];
		}
		return $out;
	}

	/**
	 * Shape and reorder a string for a single PDF line.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function display( $text, $support = null ) {
		return self::visual( self::clean( self::shape( $text ), $support ) );
	}

	/**
	 * Remove what a PDF cell cannot show.
	 *
	 * Direction marks, zero-width joiners and other format characters are not
	 * in the fonts, and tFPDF measures an unmapped character as 65535 units
	 * wide, which pushes a whole address off the page. They are dropped after
	 * shaping, when the letter forms they influenced are already chosen. A
	 * character the font genuinely lacks becomes a question mark instead of a
	 * notdef box.
	 *
	 * @param string        $text    Text.
	 * @param callable|null $support Whether the font has a glyph for a codepoint.
	 * @return string
	 */
	public static function clean( $text, $support = null ) {
		$out = '';
		foreach ( self::chars( $text ) as $char ) {
			$code = self::ord( $char );
			if ( self::is_ignorable( $code ) ) {
				continue;
			}
			if ( null !== $support && ! call_user_func( $support, $code ) ) {
				if ( self::is_mark( $code ) ) {
					// A missing diacritic only costs decoration; a question mark
					// in the middle of a name costs the name.
					continue;
				}
				$out .= '?';
				continue;
			}
			$out .= $char;
		}
		return $out;
	}

	/**
	 * Codepoints in a string that the font cannot draw.
	 *
	 * @param string        $text    Text.
	 * @param callable|null $support Whether the font has a glyph for a codepoint.
	 * @return string[]
	 */
	public static function missing( $text, $support ) {
		$missing = array();
		if ( null === $support ) {
			return $missing;
		}
		foreach ( self::chars( $text ) as $char ) {
			$code = self::ord( $char );
			if ( self::is_ignorable( $code ) || self::is_mark( $code ) || call_user_func( $support, $code ) ) {
				continue;
			}
			$missing[] = sprintf( 'U+%04X', $code );
		}
		return array_values( array_unique( $missing ) );
	}

	/**
	 * Turn presentation forms back into base letters.
	 *
	 * Text copied out of another PDF or word processor can arrive already
	 * shaped. Those characters are not in every font, so they are decomposed
	 * and shaped again for the font the invoice actually uses.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function decompose( $text ) {
		$text = (string) $text;
		if ( ! preg_match( '/[\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $text ) ) {
			return $text;
		}
		$map = self::decomposed();
		$out = '';
		foreach ( self::chars( $text ) as $char ) {
			$code = self::ord( $char );
			$out .= isset( $map[ $code ] ) ? $map[ $code ] : $char;
		}
		return $out;
	}

	/**
	 * Presentation form => base letters.
	 *
	 * @return array
	 */
	protected static function decomposed() {
		static $map = null;
		if ( null !== $map ) {
			return $map;
		}
		$map = array(
			0xFEF5 => "\u{0644}\u{0622}",
			0xFEF6 => "\u{0644}\u{0622}",
			0xFEF7 => "\u{0644}\u{0623}",
			0xFEF8 => "\u{0644}\u{0623}",
			0xFEF9 => "\u{0644}\u{0625}",
			0xFEFA => "\u{0644}\u{0625}",
			0xFEFB => "\u{0644}\u{0627}",
			0xFEFC => "\u{0644}\u{0627}",
		);
		foreach ( self::forms() as $base => $forms ) {
			foreach ( $forms as $form ) {
				if ( $form && ! isset( $map[ $form ] ) ) {
					$map[ $form ] = self::chr( $base );
				}
			}
		}
		return $map;
	}

	/**
	 * Format characters that must never reach a PDF cell.
	 *
	 * @param int $code Codepoint.
	 * @return bool
	 */
	protected static function is_ignorable( $code ) {
		return 0x00AD === $code
			|| 0x034F === $code
			|| 0x061C === $code
			|| ( $code >= 0x180B && $code <= 0x180E )
			|| ( $code >= 0x200B && $code <= 0x200F )
			|| ( $code >= 0x202A && $code <= 0x202E )
			|| ( $code >= 0x2060 && $code <= 0x2064 )
			|| ( $code >= 0x2066 && $code <= 0x206F )
			|| ( $code >= 0xFE00 && $code <= 0xFE0F )
			|| 0xFEFF === $code
			|| ( $code >= 0x1BCA0 && $code <= 0x1BCA3 )
			|| ( $code >= 0xE0000 && $code <= 0xE0FFF );
	}

	/**
	 * Break text into lines that fit a width, shaping every word first.
	 *
	 * Widths are measured on the shaped text so the caller can hand the
	 * returned logical lines to visual() afterwards.
	 *
	 * @param string   $text    Text.
	 * @param callable $measure Width function.
	 * @param float    $width   Available width.
	 * @return string[] Shaped logical lines.
	 */
	public static function wrap( $text, $measure, $width, $support = null ) {
		$lines      = array();
		$paragraphs = preg_split( '/\r\n|\r|\n/', (string) $text );

		foreach ( $paragraphs as $paragraph ) {
			$paragraph = trim( preg_replace( '/[^\S]+/u', ' ', $paragraph ) );
			if ( '' === $paragraph ) {
				continue;
			}
			$line  = '';
			$words = preg_split( '/ /u', $paragraph );
			foreach ( $words as $word ) {
				if ( '' === $word ) {
					continue;
				}
				$shaped    = self::clean( self::shape( $word ), $support );
				$candidate = '' === $line ? $shaped : $line . ' ' . $shaped;
				if ( '' !== $line && $measure( $candidate ) > $width ) {
					$lines[] = $line;
					$line    = $shaped;
				} else {
					$line = $candidate;
				}
			}
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}

		return $lines;
	}

	/**
	 * Split text into base-plus-marks clusters.
	 *
	 * @param string $text Text.
	 * @return array[] Each with base, raw and marks.
	 */
	protected static function cluster( $text ) {
		$clusters = array();
		$current  = null;
		foreach ( self::chars( $text ) as $char ) {
			$code = self::ord( $char );
			if ( self::is_mark( $code ) && null !== $current ) {
				$current['raw']   .= $char;
				$current['marks'] .= $char;
				continue;
			}
			if ( null !== $current ) {
				$clusters[] = $current;
			}
			$current = array(
				'base'  => $code,
				'raw'   => $char,
				'marks' => '',
			);
		}
		if ( null !== $current ) {
			$clusters[] = $current;
		}
		return $clusters;
	}

	/**
	 * Reverse clusters while keeping each letter's marks attached.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	protected static function reverse( $text ) {
		$clusters = self::cluster( $text );
		$mirror   = array(
			0x28 => 0x29,
			0x29 => 0x28,
			0x3C => 0x3E,
			0x3E => 0x3C,
			0x5B => 0x5D,
			0x5D => 0x5B,
			0x7B => 0x7D,
			0x7D => 0x7B,
			0xAB => 0xBB,
			0xBB => 0xAB,
		);
		$out      = '';
		for ( $i = count( $clusters ) - 1; $i >= 0; $i-- ) {
			$code = $clusters[ $i ]['base'];
			// Brackets are mirrored when a line runs right to left.
			$out .= self::chr( isset( $mirror[ $code ] ) ? $mirror[ $code ] : $code ) . $clusters[ $i ]['marks'];
		}
		return $out;
	}

	/**
	 * Whether a cluster can connect to the letter after it.
	 *
	 * @param array $cluster Cluster.
	 * @return bool
	 */
	protected static function joins_forward( $cluster ) {
		if ( isset( $cluster['ligature'] ) ) {
			return false;
		}
		$forms = self::forms();
		if ( ! isset( $forms[ $cluster['base'] ] ) ) {
			return false;
		}
		$shapes = $forms[ $cluster['base'] ];
		return ! empty( $shapes[2] ) || ! empty( $shapes[3] );
	}

	/**
	 * Whether a cluster can connect to the letter before it.
	 *
	 * @param array $cluster Cluster.
	 * @return bool
	 */
	protected static function joins_backward( $cluster ) {
		if ( isset( $cluster['ligature'] ) ) {
			return true;
		}
		$forms = self::forms();
		if ( ! isset( $forms[ $cluster['base'] ] ) ) {
			return false;
		}
		return ! empty( $forms[ $cluster['base'] ][1] );
	}

	/**
	 * Combining marks that belong to the preceding letter.
	 *
	 * @param int $code Codepoint.
	 * @return bool
	 */
	protected static function is_mark( $code ) {
		return ( $code >= 0x0610 && $code <= 0x061A )
			|| ( $code >= 0x064B && $code <= 0x065F )
			|| 0x0670 === $code
			|| ( $code >= 0x06D6 && $code <= 0x06ED )
			|| ( $code >= 0x08D3 && $code <= 0x08FF );
	}

	/**
	 * Right-to-left scripts.
	 *
	 * @param int $code Codepoint.
	 * @return bool
	 */
	protected static function is_rtl_char( $code ) {
		return ( $code >= 0x0590 && $code <= 0x05FF )
			|| ( $code >= 0x0600 && $code <= 0x06FF )
			|| ( $code >= 0x0750 && $code <= 0x077F )
			|| ( $code >= 0x08A0 && $code <= 0x08FF )
			|| ( $code >= 0xFB50 && $code <= 0xFDFF )
			|| ( $code >= 0xFE70 && $code <= 0xFEFF );
	}

	/**
	 * Latin letters, the strong left-to-right characters.
	 *
	 * @param int $code Codepoint.
	 * @return bool
	 */
	protected static function is_latin( $code ) {
		return ( $code >= 0x41 && $code <= 0x5A )
			|| ( $code >= 0x61 && $code <= 0x7A )
			|| ( $code >= 0x00C0 && $code <= 0x024F );
	}

	/**
	 * Digits of any of the three common sets.
	 *
	 * @param int $code Codepoint.
	 * @return bool
	 */
	protected static function is_number( $code ) {
		return ( $code >= 0x30 && $code <= 0x39 )
			|| ( $code >= 0x0660 && $code <= 0x0669 )
			|| ( $code >= 0x06F0 && $code <= 0x06F9 );
	}

	/**
	 * Split a UTF-8 string into characters.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	protected static function chars( $text ) {
		$chars = preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $chars ) ? $chars : array();
	}

	/**
	 * Codepoint of one UTF-8 character.
	 *
	 * @param string $char Character.
	 * @return int
	 */
	protected static function ord( $char ) {
		$bytes = unpack( 'C*', (string) $char );
		$count = count( $bytes );
		if ( 1 === $count ) {
			return $bytes[1];
		}
		if ( 2 === $count ) {
			return ( ( $bytes[1] & 0x1F ) << 6 ) | ( $bytes[2] & 0x3F );
		}
		if ( 3 === $count ) {
			return ( ( $bytes[1] & 0x0F ) << 12 ) | ( ( $bytes[2] & 0x3F ) << 6 ) | ( $bytes[3] & 0x3F );
		}
		if ( 4 === $count ) {
			return ( ( $bytes[1] & 0x07 ) << 18 ) | ( ( $bytes[2] & 0x3F ) << 12 ) | ( ( $bytes[3] & 0x3F ) << 6 ) | ( $bytes[4] & 0x3F );
		}
		return 0;
	}

	/**
	 * UTF-8 string for a codepoint.
	 *
	 * @param int $code Codepoint.
	 * @return string
	 */
	protected static function chr( $code ) {
		if ( $code < 0x80 ) {
			return chr( $code );
		}
		if ( $code < 0x800 ) {
			return chr( 0xC0 | ( $code >> 6 ) ) . chr( 0x80 | ( $code & 0x3F ) );
		}
		if ( $code < 0x10000 ) {
			return chr( 0xE0 | ( $code >> 12 ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
		}
		return chr( 0xF0 | ( $code >> 18 ) ) . chr( 0x80 | ( ( $code >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
	}
}
