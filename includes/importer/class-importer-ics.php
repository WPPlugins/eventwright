<?php
/**
 * Import events from an iCalendar (.ics) file or feed: Google Calendar, Outlook, Apple, or any other.
 *
 * This class holds the parser and the importer. The admin screen is in class-importer-ics-page.php.
 *
 * @package Eventwright
 */

namespace Eventwright\Importer;

use Eventwright\Occurrences;
use Eventwright\Post_Types;
use Eventwright\Recurrence;

defined( 'ABSPATH' ) || exit;

/**
 * iCalendar parser and importer.
 */
class ICS {

	const UID_KEY    = '_evwr_ics_uid';
	const RUNS       = 'evwr_ics_imports';
	const MAX_BYTES  = 5242880; // 5 MB.
	const MAX_EVENTS = 1000;
	const KEEP_RUNS  = 5;

	/**
	 * Windows time zone names (used by Outlook) mapped to IANA names. Not complete; unknown names fall back to the site time zone.
	 *
	 * @var array
	 */
	const WINDOWS_ZONES = array(
		'dateline standard time'          => 'Etc/GMT+12',
		'hawaiian standard time'          => 'Pacific/Honolulu',
		'alaskan standard time'           => 'America/Anchorage',
		'pacific standard time'           => 'America/Los_Angeles',
		'mountain standard time'          => 'America/Denver',
		'us mountain standard time'       => 'America/Phoenix',
		'central standard time'           => 'America/Chicago',
		'canada central standard time'    => 'America/Regina',
		'central america standard time'   => 'America/Guatemala',
		'central standard time (mexico)'  => 'America/Mexico_City',
		'eastern standard time'           => 'America/New_York',
		'us eastern standard time'        => 'America/Indiana/Indianapolis',
		'atlantic standard time'          => 'America/Halifax',
		'newfoundland standard time'      => 'America/St_Johns',
		'sa eastern standard time'        => 'America/Cayenne',
		'e. south america standard time'  => 'America/Sao_Paulo',
		'argentina standard time'         => 'America/Argentina/Buenos_Aires',
		'greenwich standard time'         => 'Atlantic/Reykjavik',
		'gmt standard time'               => 'Europe/London',
		'utc'                             => 'UTC',
		'w. europe standard time'         => 'Europe/Berlin',
		'central europe standard time'    => 'Europe/Budapest',
		'central european standard time'  => 'Europe/Warsaw',
		'romance standard time'           => 'Europe/Paris',
		'e. europe standard time'         => 'Europe/Chisinau',
		'fle standard time'               => 'Europe/Kiev',
		'gtb standard time'               => 'Europe/Bucharest',
		'turkey standard time'            => 'Europe/Istanbul',
		'russian standard time'           => 'Europe/Moscow',
		'israel standard time'            => 'Asia/Jerusalem',
		'south africa standard time'      => 'Africa/Johannesburg',
		'egypt standard time'             => 'Africa/Cairo',
		'arab standard time'              => 'Asia/Riyadh',
		'arabian standard time'           => 'Asia/Dubai',
		'india standard time'             => 'Asia/Kolkata',
		'china standard time'             => 'Asia/Shanghai',
		'singapore standard time'         => 'Asia/Singapore',
		'tokyo standard time'             => 'Asia/Tokyo',
		'korea standard time'             => 'Asia/Seoul',
		'aus eastern standard time'       => 'Australia/Sydney',
		'e. australia standard time'      => 'Australia/Brisbane',
		'new zealand standard time'       => 'Pacific/Auckland',
	);

	/* ---------------------------------------------------------------------
	 * Parsing
	 * ------------------------------------------------------------------ */

	/**
	 * Parse calendar text into normalised events.
	 *
	 * @param string $text Raw .ics text.
	 * @return array|\WP_Error { events: array[], skipped: array[], warnings: string[], calendar: string }
	 */
	public static function parse( $text ) {
		$text = self::clean_text( $text );
		if ( false === stripos( $text, 'BEGIN:VCALENDAR' ) ) {
			return new \WP_Error( 'evwr_ics_invalid', __( 'This does not look like a calendar file (.ics).', 'eventwright' ) );
		}
		$lines    = self::unfold( $text );
		$cal      = array(
			'name' => '',
			'tz'   => '',
		);
		$vevents  = array();
		$current  = null;
		$depth    = 0;
		$warnings = array();
		foreach ( $lines as $line ) {
			$prop = self::parse_line( $line );
			if ( ! $prop ) {
				continue;
			}
			if ( 'BEGIN' === $prop['name'] ) {
				if ( 'VEVENT' === strtoupper( $prop['value'] ) ) {
					$current = array();
					$depth   = 0;
				} elseif ( null !== $current ) {
					++$depth; // A nested component such as VALARM.
				}
				continue;
			}
			if ( 'END' === $prop['name'] ) {
				if ( null !== $current && 'VEVENT' === strtoupper( $prop['value'] ) && 0 === $depth ) {
					$vevents[] = $current;
					$current   = null;
				} elseif ( null !== $current && $depth > 0 ) {
					--$depth;
				}
				continue;
			}
			if ( null !== $current ) {
				if ( 0 === $depth ) {
					$current[ $prop['name'] ][] = $prop;
				}
				continue;
			}
			if ( 'X-WR-CALNAME' === $prop['name'] ) {
				$cal['name'] = self::unescape( $prop['value'] );
			} elseif ( 'X-WR-TIMEZONE' === $prop['name'] ) {
				$cal['tz'] = self::unescape( $prop['value'] );
			}
		}

		$unknown_zones = array();
		$events        = array();
		$skipped       = array();
		$overrides     = array();
		foreach ( $vevents as $props ) {
			$ev = self::normalize_event( $props, $cal, $unknown_zones );
			if ( 'skip' === $ev['kind'] ) {
				$skipped[] = $ev['info'];
				continue;
			}
			if ( 'cancelled' === $ev['kind'] ) {
				$skipped[] = $ev['info'];
				continue;
			}
			if ( ! empty( $ev['info']['recurrence_id'] ) ) {
				$overrides[] = $ev['info'];
				continue;
			}
			$events[ $ev['info']['uid'] ] = $ev['info'];
		}
		// Edited single dates of a series: skip that date in the series and import the edit as its own event.
		foreach ( $overrides as $ov ) {
			if ( isset( $events[ $ov['uid'] ] ) && $events[ $ov['uid'] ]['rule_raw'] ) {
				$events[ $ov['uid'] ]['exdates'][] = substr( $ov['recurrence_id'], 0, 10 );
				$events[ $ov['uid'] ]['notes'][]   = 'override';
			}
			$ov['uid']                        = $ov['uid'] . '#' . $ov['recurrence_id'];
			$ov['recurrence_id']              = '';
			$ov['rule_raw']                   = '';
			$events[ $ov['uid'] ] = $ov;
		}
		// Rules: keep as a rule when the plugin can express it, otherwise list the dates.
		foreach ( $events as $uid => $ev ) {
			$events[ $uid ] = self::apply_recurrence( $ev );
		}
		if ( count( $events ) > self::MAX_EVENTS ) {
			$warnings[] = sprintf(
				/* translators: 1: maximum, 2: number found */
				__( 'The file has %2$d events. Only the first %1$d are imported; import the file again after removing those to get the rest.', 'eventwright' ),
				self::MAX_EVENTS,
				count( $events )
			);
			$events = array_slice( $events, 0, self::MAX_EVENTS, true );
		}
		foreach ( array_keys( $unknown_zones ) as $zone ) {
			$warnings[] = sprintf(
				/* translators: %s: time zone name from the file */
				__( 'The time zone "%s" is not known here, so those times were read as your site time zone.', 'eventwright' ),
				$zone
			);
		}
		return array(
			'events'   => array_values( $events ),
			'skipped'  => $skipped,
			'warnings' => $warnings,
			'calendar' => $cal['name'],
		);
	}

	/**
	 * Strip a BOM, fix the encoding and the line endings.
	 *
	 * @param string $text Raw.
	 * @return string
	 */
	public static function clean_text( $text ) {
		$text = (string) $text;
		if ( 0 === strpos( $text, "\xEF\xBB\xBF" ) ) {
			$text = substr( $text, 3 );
		}
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$text = mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' );
		}
		return str_replace( array( "\r\n", "\r" ), "\n", $text );
	}

	/**
	 * Join folded lines (a line starting with a space or tab continues the previous one).
	 *
	 * @param string $text Text with "\n" line ends.
	 * @return string[]
	 */
	public static function unfold( $text ) {
		$text = preg_replace( "/\n[ \t]/", '', $text );
		return array_values( array_filter( explode( "\n", $text ), 'strlen' ) );
	}

	/**
	 * Split one content line into name, parameters and value.
	 *
	 * @param string $line Unfolded line.
	 * @return array|null { name, params, value }
	 */
	public static function parse_line( $line ) {
		if ( ! preg_match( '/^([A-Za-z0-9-]+)((?:;[A-Za-z0-9-]+=(?:"[^"]*"|[^;:"]*)(?:,(?:"[^"]*"|[^;:",]*))*)*):(.*)$/s', $line, $m ) ) {
			return null;
		}
		$params = array();
		if ( '' !== $m[2] && preg_match_all( '/;([A-Za-z0-9-]+)=((?:"[^"]*"|[^;:"]*)(?:,(?:"[^"]*"|[^;:",]*))*)/', $m[2], $pm, PREG_SET_ORDER ) ) {
			foreach ( $pm as $p ) {
				$params[ strtoupper( $p[1] ) ] = trim( $p[2], '"' );
			}
		}
		return array(
			'name'   => strtoupper( $m[1] ),
			'params' => $params,
			'value'  => $m[3],
		);
	}

	/**
	 * Unescape TEXT values: \n \N \, \; \\.
	 *
	 * @param string $value Raw.
	 * @return string
	 */
	public static function unescape( $value ) {
		return preg_replace_callback(
			'/\\\\([nN,;\\\\])/',
			function ( $m ) {
				return in_array( $m[1], array( 'n', 'N' ), true ) ? "\n" : $m[1];
			},
			(string) $value
		);
	}

	/**
	 * First value of a property.
	 *
	 * @param array  $props Properties of a VEVENT.
	 * @param string $name  Name.
	 * @return array|null
	 */
	private static function first( array $props, $name ) {
		return isset( $props[ $name ][0] ) ? $props[ $name ][0] : null;
	}

	/**
	 * Time zone to use for a TZID (IANA name), or '' when unknown.
	 *
	 * @param string $tzid          Value from the file.
	 * @param array  $unknown_zones Collects unknown names.
	 * @return string
	 */
	public static function resolve_zone( $tzid, array &$unknown_zones = array() ) {
		$tzid = trim( (string) $tzid );
		if ( '' === $tzid ) {
			return '';
		}
		if ( in_array( $tzid, timezone_identifiers_list(), true ) ) {
			return $tzid;
		}
		$lower = strtolower( $tzid );
		if ( isset( self::WINDOWS_ZONES[ $lower ] ) ) {
			return self::WINDOWS_ZONES[ $lower ];
		}
		// Prefixed ids such as "/mozilla.org/20050126_1/America/New_York".
		if ( preg_match( '#([A-Za-z_]+/[A-Za-z_+\-0-9]+(?:/[A-Za-z_]+)?)$#', $tzid, $m ) && in_array( $m[1], timezone_identifiers_list(), true ) ) {
			return $m[1];
		}
		$unknown_zones[ $tzid ] = true;
		return '';
	}

	/**
	 * Convert a DATE or DATE-TIME value.
	 *
	 * @param array  $prop          Property {params, value}.
	 * @param string $default_zone  Calendar time zone (X-WR-TIMEZONE), used for floating times.
	 * @param array  $unknown_zones Collects unknown names.
	 * @param string $to_zone       For an end time: convert into this zone (the start's zone).
	 * @return array|null { local, zone, all_day }
	 */
	public static function parse_datetime( $prop, $default_zone, array &$unknown_zones, $to_zone = null ) {
		if ( ! $prop ) {
			return null;
		}
		$value  = trim( $prop['value'] );
		$params = $prop['params'];
		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $value, $m ) ) {
			if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				return null;
			}
			return array(
				'local'   => $m[1] . '-' . $m[2] . '-' . $m[3] . ' 00:00:00',
				'zone'    => '',
				'all_day' => true,
			);
		}
		if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})?(Z)?$/i', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$local = sprintf( '%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], '' === $m[6] ? '00' : $m[6] );
		$utc   = ! empty( $m[7] );
		$zone  = '';
		if ( $utc ) {
			$dt    = new \DateTimeImmutable( $local, new \DateTimeZone( 'UTC' ) );
			$site  = wp_timezone();
			$local = $dt->setTimezone( $site )->format( 'Y-m-d H:i:s' );
			$zone  = '';
			if ( null !== $to_zone && '' !== $to_zone ) {
				$local = $dt->setTimezone( new \DateTimeZone( $to_zone ) )->format( 'Y-m-d H:i:s' );
				$zone  = $to_zone;
			}
		} elseif ( ! empty( $params['TZID'] ) ) {
			$zone = self::resolve_zone( $params['TZID'], $unknown_zones );
		}
		if ( ! $utc && null !== $to_zone && $zone !== $to_zone ) {
			// End in another zone than the start: express it in the start's zone.
			$from  = new \DateTimeZone( '' === $zone ? wp_timezone_string() : $zone );
			$to    = new \DateTimeZone( '' === $to_zone ? wp_timezone_string() : $to_zone );
			$local = ( new \DateTimeImmutable( $local, $from ) )->setTimezone( $to )->format( 'Y-m-d H:i:s' );
			$zone  = $to_zone;
		}
		return array(
			'local'   => $local,
			'zone'    => $zone,
			'all_day' => false,
		);
	}

	/**
	 * Parse an RFC 5545 DURATION (P1DT2H30M, PT45M, P2W) into seconds.
	 *
	 * @param string $value Duration.
	 * @return int|null
	 */
	public static function parse_duration( $value ) {
		if ( ! preg_match( '/^([+-])?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/i', trim( (string) $value ), $m ) ) {
			return null;
		}
		$secs = ( (int) ( isset( $m[2] ) ? $m[2] : 0 ) * 7 + (int) ( isset( $m[3] ) ? $m[3] : 0 ) ) * DAY_IN_SECONDS
			+ (int) ( isset( $m[4] ) ? $m[4] : 0 ) * HOUR_IN_SECONDS
			+ (int) ( isset( $m[5] ) ? $m[5] : 0 ) * MINUTE_IN_SECONDS
			+ (int) ( isset( $m[6] ) ? $m[6] : 0 );
		return '-' === $m[1] ? -$secs : $secs;
	}

	/**
	 * Add seconds to a local date-time.
	 *
	 * @param string $local Local 'Y-m-d H:i:s'.
	 * @param int    $secs  Seconds.
	 * @return string
	 */
	private static function add_seconds( $local, $secs ) {
		return gmdate( 'Y-m-d H:i:s', strtotime( $local . ' UTC' ) + $secs );
	}

	/**
	 * Turn one VEVENT into a normalised event.
	 *
	 * @param array $props         Properties.
	 * @param array $cal           Calendar info.
	 * @param array $unknown_zones Collects unknown zone names.
	 * @return array { kind: ok|cancelled|skip, info: array }
	 */
	private static function normalize_event( array $props, array $cal, array &$unknown_zones ) {
		$text = function ( $name ) use ( $props ) {
			$p = self::first( $props, $name );
			return $p ? trim( self::unescape( $p['value'] ) ) : '';
		};
		$title = sanitize_text_field( $text( 'SUMMARY' ) );
		$uid   = $text( 'UID' );

		$default_zone = self::resolve_zone( $cal['tz'], $unknown_zones );
		$start        = self::parse_datetime( self::first( $props, 'DTSTART' ), $default_zone, $unknown_zones );
		$status       = strtoupper( $text( 'STATUS' ) );
		if ( ! $start ) {
			return array(
				'kind' => 'skip',
				'info' => array(
					'title'  => $title,
					'reason' => 'nodate',
				),
			);
		}
		if ( 'CANCELLED' === $status ) {
			return array(
				'kind' => 'cancelled',
				'info' => array(
					'title'  => $title,
					'reason' => 'cancelled',
					'start'  => $start['local'],
				),
			);
		}
		$zone = $start['zone'];
		if ( $start['all_day'] ) {
			$s_local = substr( $start['local'], 0, 10 ) . ' 00:00:00';
			$end     = self::parse_datetime( self::first( $props, 'DTEND' ), $default_zone, $unknown_zones );
			if ( $end && $end['all_day'] && substr( $end['local'], 0, 10 ) > substr( $s_local, 0, 10 ) ) {
				$last = gmdate( 'Y-m-d', strtotime( substr( $end['local'], 0, 10 ) . ' UTC' ) - DAY_IN_SECONDS ); // DTEND is exclusive.
			} else {
				$last = substr( $s_local, 0, 10 );
				$dur  = self::first( $props, 'DURATION' );
				$secs = $dur ? self::parse_duration( $dur['value'] ) : null;
				if ( $secs && $secs > DAY_IN_SECONDS ) {
					$last = gmdate( 'Y-m-d', strtotime( $s_local . ' UTC' ) + $secs - 1 );
				}
			}
			$e_local = $last . ' 23:59:59';
		} else {
			$s_local = $start['local'];
			$end     = self::parse_datetime( self::first( $props, 'DTEND' ), $default_zone, $unknown_zones, $zone );
			if ( $end && ! $end['all_day'] && $end['local'] >= $s_local ) {
				$e_local = $end['local'];
			} else {
				$dur  = self::first( $props, 'DURATION' );
				$secs = $dur ? self::parse_duration( $dur['value'] ) : null;
				$e_local = null !== $secs && $secs > 0 ? self::add_seconds( $s_local, $secs ) : $s_local;
			}
		}
		if ( '' === $uid ) {
			$uid = 'noid-' . md5( $title . '|' . $s_local );
		}
		$categories = array();
		foreach ( isset( $props['CATEGORIES'] ) ? $props['CATEGORIES'] : array() as $c ) {
			// Split on unescaped commas only.
			foreach ( preg_split( '/(?<!\\\\),/', $c['value'] ) as $name ) {
				$name = sanitize_text_field( self::unescape( $name ) );
				if ( '' !== $name ) {
					$categories[] = mb_substr( $name, 0, 80 );
				}
			}
		}
		$exdates = array();
		foreach ( isset( $props['EXDATE'] ) ? $props['EXDATE'] : array() as $ex ) {
			foreach ( explode( ',', $ex['value'] ) as $v ) {
				$d = self::parse_datetime(
					array(
						'params' => $ex['params'],
						'value'  => $v,
					),
					$default_zone,
					$unknown_zones,
					$zone
				);
				if ( $d ) {
					$exdates[] = substr( $d['local'], 0, 10 );
				}
			}
		}
		$rdates = array();
		foreach ( isset( $props['RDATE'] ) ? $props['RDATE'] : array() as $rd ) {
			foreach ( explode( ',', $rd['value'] ) as $v ) {
				$v = explode( '/', $v )[0]; // A PERIOD: use its start.
				$d = self::parse_datetime(
					array(
						'params' => $rd['params'],
						'value'  => $v,
					),
					$default_zone,
					$unknown_zones,
					$zone
				);
				if ( $d ) {
					$ds       = $start['all_day'] ? substr( $d['local'], 0, 10 ) . ' 00:00:00' : $d['local'];
					$rdates[] = array(
						'start' => $ds,
						'end'   => self::add_seconds( $ds, strtotime( $e_local . ' UTC' ) - strtotime( $s_local . ' UTC' ) ),
					);
				}
			}
		}
		$rid = '';
		$rp  = self::first( $props, 'RECURRENCE-ID' );
		if ( $rp ) {
			$rd  = self::parse_datetime( $rp, $default_zone, $unknown_zones, $zone );
			$rid = $rd ? $rd['local'] : '';
		}
		$rrule = $text( 'RRULE' );
		$geo   = '';
		$gp    = self::first( $props, 'GEO' );
		if ( $gp && preg_match( '/^(-?\d+(?:\.\d+)?);(-?\d+(?:\.\d+)?)$/', trim( $gp['value'] ), $gm ) ) {
			$geo = array( (float) $gm[1], (float) $gm[2] );
		}
		$url_p = self::first( $props, 'URL' );
		$url   = $url_p ? esc_url_raw( trim( $url_p['value'] ), array( 'http', 'https' ) ) : '';
		return array(
			'kind' => 'ok',
			'info' => array(
				'uid'           => $uid,
				'title'         => '' !== $title ? $title : __( '(no title)', 'eventwright' ),
				'description'   => self::description_html( $text( 'DESCRIPTION' ) ),
				'location'      => sanitize_text_field( $text( 'LOCATION' ) ),
				'geo'           => $geo,
				'url'           => $url,
				'categories'    => array_values( array_unique( array_slice( $categories, 0, 10 ) ) ),
				'start'         => $s_local,
				'end'           => $e_local,
				'all_day'       => (bool) $start['all_day'],
				'zone'          => $zone,
				'rule_raw'      => $rrule,
				'rule'          => null,
				'exdates'       => array_values( array_unique( $exdates ) ),
				'rdates'        => $rdates,
				'recurrence_id' => $rid,
				'expanded'      => 0,
				'notes'         => array(),
			),
		);
	}

	/**
	 * Safe HTML for a description.
	 *
	 * @param string $text Unescaped text (may contain HTML, as Google exports do).
	 * @return string
	 */
	public static function description_html( $text ) {
		$text = trim( (string) $text );
		if ( '' === $text ) {
			return '';
		}
		if ( preg_match( '/<\/?[a-z][^>]*>/i', $text ) ) {
			return trim( wpautop( wp_kses_post( $text ) ) );
		}
		return trim( wpautop( make_clickable( esc_html( $text ) ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Repeats
	 * ------------------------------------------------------------------ */

	/**
	 * Map an RRULE onto the plugin's recurrence rule, or expand it into explicit dates.
	 *
	 * @param array $ev Normalised event.
	 * @return array
	 */
	private static function apply_recurrence( array $ev ) {
		$rdates  = $ev['rdates'];
		$exdates = $ev['exdates'];
		if ( '' === $ev['rule_raw'] ) {
			if ( $rdates || $exdates ) {
				$ev['rule'] = array(
					'freq'    => 'none',
					'rdates'  => $rdates,
					'exdates' => $exdates,
				);
			}
			return $ev;
		}
		$parts = self::rrule_parts( $ev['rule_raw'] );
		if ( isset( $parts['FREQ'] ) && in_array( $parts['FREQ'], array( 'HOURLY', 'MINUTELY', 'SECONDLY' ), true ) ) {
			$ev['notes'][] = 'too_frequent';
			if ( $rdates || $exdates ) {
				$ev['rule'] = array(
					'freq'    => 'none',
					'rdates'  => $rdates,
					'exdates' => $exdates,
				);
			}
			return $ev;
		}
		$rule = Recurrence::parse_rrule( $ev['rule_raw'], $ev['start'] );
		if ( $rule && 'none' !== $rule['freq'] ) {
			$rule['rdates']  = $rdates;
			$rule['exdates'] = $exdates;
			$ev['rule']      = $rule;
			return $ev;
		}
		// Not expressible as one of our rules: list the dates.
		$dates = self::expand_rrule( $parts, $ev['start'] );
		if ( ! $dates ) {
			$ev['notes'][] = 'rule_unreadable';
			return $ev;
		}
		$dur   = strtotime( $ev['end'] . ' UTC' ) - strtotime( $ev['start'] . ' UTC' );
		$extra = array();
		foreach ( $dates as $d ) {
			if ( $d === $ev['start'] ) {
				continue;
			}
			$extra[] = array(
				'start' => $d,
				'end'   => self::add_seconds( $d, $dur ),
			);
		}
		$ev['rule']     = array(
			'freq'    => 'none',
			'rdates'  => array_merge( $extra, $rdates ),
			'exdates' => $exdates,
		);
		$ev['expanded'] = count( $dates );
		$ev['notes'][]  = 'expanded';
		if ( empty( $parts['COUNT'] ) && empty( $parts['UNTIL'] ) ) {
			$ev['notes'][] = 'open_ended';
		}
		return $ev;
	}

	/**
	 * RRULE text into an upper-case part map.
	 *
	 * @param string $rrule RRULE value.
	 * @return array
	 */
	private static function rrule_parts( $rrule ) {
		$parts = array();
		foreach ( explode( ';', preg_replace( '/^RRULE:/i', '', trim( $rrule ) ) ) as $pair ) {
			if ( false !== strpos( $pair, '=' ) ) {
				list( $k, $v )             = explode( '=', $pair, 2 );
				$parts[ strtoupper( $k ) ] = strtoupper( trim( $v ) );
			}
		}
		return $parts;
	}

	/**
	 * Expand an RRULE into start date-times, walking day by day.
	 * Supports FREQ DAILY/WEEKLY/MONTHLY/YEARLY, INTERVAL, COUNT, UNTIL, BYMONTH, BYMONTHDAY (also negative),
	 * BYDAY (also 2TU, -1FR), BYSETPOS and WKST. Open-ended rules are listed for the next two years.
	 *
	 * @param array  $parts RRULE parts.
	 * @param string $start Local start 'Y-m-d H:i:s'.
	 * @return string[] Local start date-times.
	 */
	public static function expand_rrule( array $parts, $start ) {
		$freq = isset( $parts['FREQ'] ) ? $parts['FREQ'] : '';
		if ( ! in_array( $freq, array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ), true ) ) {
			return array();
		}
		$interval = isset( $parts['INTERVAL'] ) ? max( 1, (int) $parts['INTERVAL'] ) : 1;
		$time     = substr( $start, 11 );
		$first    = substr( $start, 0, 10 );
		$first_ts = strtotime( $first . ' UTC' );
		$max      = isset( $parts['COUNT'] ) ? max( 1, min( Recurrence::MAX_ROWS, (int) $parts['COUNT'] ) ) : Recurrence::MAX_ROWS;
		$limit    = gmdate( 'Y-m-d', max( time(), $first_ts ) + Recurrence::HORIZON_DAYS * DAY_IN_SECONDS );
		if ( ! empty( $parts['UNTIL'] ) && preg_match( '/^(\d{4})(\d{2})(\d{2})/', $parts['UNTIL'], $um ) ) {
			$limit = $um[1] . '-' . $um[2] . '-' . $um[3];
		} elseif ( isset( $parts['COUNT'] ) ) {
			$limit = '9999-12-31';
		}
		$days_map = array( 'SU' => 0, 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6 );
		$wkst     = isset( $parts['WKST'], $days_map[ $parts['WKST'] ] ) ? $days_map[ $parts['WKST'] ] : 1;
		$bymonth  = isset( $parts['BYMONTH'] ) ? array_map( 'intval', explode( ',', $parts['BYMONTH'] ) ) : array();
		$bymday   = isset( $parts['BYMONTHDAY'] ) ? array_map( 'intval', explode( ',', $parts['BYMONTHDAY'] ) ) : array();
		$setpos   = isset( $parts['BYSETPOS'] ) ? array_map( 'intval', explode( ',', $parts['BYSETPOS'] ) ) : array();
		$byday    = array();
		if ( isset( $parts['BYDAY'] ) ) {
			foreach ( explode( ',', $parts['BYDAY'] ) as $b ) {
				if ( preg_match( '/^([+-]?\d{1,2})?(SU|MO|TU|WE|TH|FR|SA)$/', $b, $bm ) ) {
					$byday[] = array(
						'n'   => '' === $bm[1] ? 0 : (int) $bm[1],
						'dow' => $days_map[ $bm[2] ],
					);
				}
			}
		}
		$s_y   = (int) substr( $first, 0, 4 );
		$s_m   = (int) substr( $first, 5, 2 );
		$s_d   = (int) substr( $first, 8, 2 );
		$s_dow = (int) gmdate( 'w', $first_ts );

		// Does a day satisfy the BY* filters (without BYSETPOS)?
		$by_ok = function ( $y, $m, $d ) use ( $freq, $bymonth, $bymday, $byday, $s_m, $s_d, $s_dow ) {
			$ts  = gmmktime( 0, 0, 0, $m, $d, $y );
			$dow = (int) gmdate( 'w', $ts );
			$dim = (int) gmdate( 't', $ts );
			if ( $bymonth && ! in_array( $m, $bymonth, true ) ) {
				return false;
			}
			if ( ! $bymday && ! $byday ) {
				if ( 'WEEKLY' === $freq ) {
					return $dow === $s_dow;
				}
				if ( 'MONTHLY' === $freq ) {
					return $d === $s_d;
				}
				if ( 'YEARLY' === $freq ) {
					return $d === $s_d && ( $bymonth || $m === $s_m );
				}
				return true;
			}
			if ( $bymday ) {
				$ok = false;
				foreach ( $bymday as $n ) {
					if ( $n === $d || ( $n < 0 && $dim + $n + 1 === $d ) ) {
						$ok = true;
					}
				}
				if ( ! $ok ) {
					return false;
				}
			}
			if ( $byday ) {
				$ok = false;
				foreach ( $byday as $b ) {
					if ( $b['dow'] !== $dow ) {
						continue;
					}
					if ( 0 === $b['n'] ) {
						$ok = true;
					} elseif ( $b['n'] > 0 && (int) ceil( $d / 7 ) === $b['n'] ) {
						$ok = true;
					} elseif ( $b['n'] < 0 && (int) ceil( ( $dim - $d + 1 ) / 7 ) === -$b['n'] ) {
						$ok = true;
					}
				}
				if ( ! $ok ) {
					return false;
				}
			}
			return true;
		};

		$out  = array();
		$ts   = $first_ts;
		$last = strtotime( $limit . ' UTC' );
		$iter = 0;
		while ( $ts <= $last && count( $out ) < $max && $iter++ < 12000 ) {
			$y   = (int) gmdate( 'Y', $ts );
			$m   = (int) gmdate( 'n', $ts );
			$d   = (int) gmdate( 'j', $ts );
			$dow = (int) gmdate( 'w', $ts );
			$ok  = false;
			switch ( $freq ) {
				case 'DAILY':
					$ok = 0 === (int) ( ( $ts - $first_ts ) / DAY_IN_SECONDS ) % $interval;
					break;
				case 'WEEKLY':
					$a  = (int) floor( ( $first_ts / DAY_IN_SECONDS + 4 - $wkst ) / 7 ); // 1970-01-01 was a Thursday (4).
					$b  = (int) floor( ( $ts / DAY_IN_SECONDS + 4 - $wkst ) / 7 );
					$ok = 0 === ( $b - $a ) % $interval;
					break;
				case 'MONTHLY':
					$ok = 0 === ( ( $y - $s_y ) * 12 + $m - $s_m ) % $interval;
					break;
				case 'YEARLY':
					$ok = 0 === ( $y - $s_y ) % $interval;
					break;
			}
			if ( $ok && $by_ok( $y, $m, $d ) ) {
				if ( $setpos && in_array( $freq, array( 'MONTHLY', 'YEARLY' ), true ) ) {
					$set = array();
					for ( $i = 1, $dim = (int) gmdate( 't', $ts ); $i <= $dim; $i++ ) {
						if ( $by_ok( $y, $m, $i ) ) {
							$set[] = $i;
						}
					}
					$pos = array_search( $d, $set, true );
					$ok  = false !== $pos && ( in_array( $pos + 1, $setpos, true ) || in_array( $pos - count( $set ), $setpos, true ) );
				}
				if ( $ok ) {
					$out[] = gmdate( 'Y-m-d', $ts ) . ' ' . $time;
				}
			}
			$ts += DAY_IN_SECONDS;
		}
		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Fetching
	 * ------------------------------------------------------------------ */

	/**
	 * Download a calendar feed. Only https (webcal:// is read as https://).
	 *
	 * @param string $url Address.
	 * @return string|\WP_Error Calendar text.
	 */
	public static function fetch( $url ) {
		$url = trim( (string) $url );
		if ( 0 === stripos( $url, 'webcal://' ) ) {
			$url = 'https://' . substr( $url, 9 );
		}
		$url = esc_url_raw( $url, array( 'https' ) );
		if ( '' === $url || 0 !== strpos( $url, 'https://' ) ) {
			return new \WP_Error( 'evwr_ics_url', __( 'Enter a link that starts with https://', 'eventwright' ) );
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 3,
				'limit_response_size' => self::MAX_BYTES + 1,
				'user-agent'          => 'Eventwright/' . EVWR_VERSION . ' (WordPress plugin; ' . home_url( '/' ) . ')',
				'headers'             => array( 'Accept' => 'text/calendar, text/plain;q=0.8, */*;q=0.5' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'evwr_ics_http', __( 'The calendar link could not be reached. Check the address, or download the file and upload it instead.', 'eventwright' ) );
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new \WP_Error( 'evwr_ics_http', __( 'The calendar link did not answer with a calendar. Check that it is public.', 'eventwright' ) );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return new \WP_Error( 'evwr_ics_size', __( 'The calendar is larger than 5 MB. Export a shorter period and try again.', 'eventwright' ) );
		}
		return $body;
	}

	/* ---------------------------------------------------------------------
	 * Importing
	 * ------------------------------------------------------------------ */

	/**
	 * Existing event with a UID.
	 *
	 * @param string $uid UID.
	 * @return int Post ID or 0.
	 */
	public static function find_event( $uid ) {
		$ids = get_posts(
			array(
				'post_type'      => Post_Types::EVENT,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => self::UID_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $uid, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Counts for the preview, before anything is saved.
	 *
	 * @param array $parsed Result of parse().
	 * @return array
	 */
	public static function summarize( array $parsed ) {
		$s = array(
			'total'      => count( $parsed['events'] ),
			'new'        => 0,
			'update'     => 0,
			'cancelled'  => 0,
			'nodate'     => 0,
			'rules'      => 0,
			'expanded'   => 0,
			'all_day'    => 0,
			'venues_new' => 0,
			'cats_new'   => 0,
			'sample'     => array(),
		);
		$venues = array();
		$cats   = array();
		foreach ( $parsed['skipped'] as $sk ) {
			if ( 'cancelled' === $sk['reason'] ) {
				++$s['cancelled'];
			} else {
				++$s['nodate'];
			}
		}
		foreach ( $parsed['events'] as $ev ) {
			if ( self::find_event( $ev['uid'] ) ) {
				++$s['update'];
			} else {
				++$s['new'];
			}
			if ( $ev['all_day'] ) {
				++$s['all_day'];
			}
			if ( $ev['rule'] && 'none' !== $ev['rule']['freq'] ) {
				++$s['rules'];
			}
			if ( $ev['expanded'] ) {
				++$s['expanded'];
			}
			if ( '' !== $ev['location'] && ! self::find_venue( $ev['location'] ) ) {
				$venues[ strtolower( $ev['location'] ) ] = true;
			}
			foreach ( $ev['categories'] as $c ) {
				if ( ! term_exists( $c, Post_Types::CATEGORY ) ) {
					$cats[ strtolower( $c ) ] = true;
				}
			}
			if ( count( $s['sample'] ) < 8 ) {
				$s['sample'][] = array(
					'title' => $ev['title'],
					'start' => $ev['start'],
					'all'   => $ev['all_day'],
				);
			}
		}
		$s['venues_new'] = count( $venues );
		$s['cats_new']   = count( $cats );
		return $s;
	}

	/**
	 * Venue with this exact name.
	 *
	 * @param string $name Name.
	 * @return int
	 */
	private static function find_venue( $name ) {
		$ids = get_posts(
			array(
				'post_type'      => Post_Types::VENUE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'title'          => $name,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Import normalised events.
	 *
	 * @param array  $parsed Result of parse().
	 * @param string $source Where it came from (file name or address), for the report.
	 * @return array Report.
	 */
	public static function import( array $parsed, $source = '' ) {
		$run = array(
			'id'        => wp_generate_password( 12, false ),
			'time'      => time(),
			'source'    => mb_substr( (string) $source, 0, 200 ),
			'created'   => array(),
			'updated'   => array(),
			'venues'    => array(),
			'terms'     => array(),
			'cancelled' => array(),
			'nodate'    => 0,
			'expanded'  => array(),
			'open_end'  => array(),
			'unreadable' => array(),
			'too_often' => array(),
			'rules'     => 0,
			'warnings'  => isset( $parsed['warnings'] ) ? $parsed['warnings'] : array(),
			'undone'    => false,
		);
		foreach ( $parsed['skipped'] as $sk ) {
			if ( 'cancelled' === $sk['reason'] ) {
				$run['cancelled'][] = $sk['title'];
			} else {
				++$run['nodate'];
			}
		}
		wp_defer_term_counting( true );
		foreach ( $parsed['events'] as $ev ) {
			$existing = self::find_event( $ev['uid'] );
			$id       = self::save_event( $ev, $existing, $run );
			if ( ! $id ) {
				continue;
			}
			if ( $existing ) {
				$run['updated'][] = $id;
			} else {
				$run['created'][] = $id;
			}
			if ( $ev['rule'] && 'none' !== $ev['rule']['freq'] ) {
				++$run['rules'];
			}
			if ( in_array( 'expanded', $ev['notes'], true ) ) {
				$run['expanded'][] = array( $ev['title'], (int) $ev['expanded'] );
			}
			if ( in_array( 'open_ended', $ev['notes'], true ) ) {
				$run['open_end'][] = $ev['title'];
			}
			if ( in_array( 'rule_unreadable', $ev['notes'], true ) ) {
				$run['unreadable'][] = $ev['title'];
			}
			if ( in_array( 'too_frequent', $ev['notes'], true ) ) {
				$run['too_often'][] = $ev['title'];
			}
		}
		wp_defer_term_counting( false );
		wp_cache_set( 'last_changed', microtime(), 'eventwright' );
		self::remember_run( $run );
		return $run;
	}

	/**
	 * Create or update one event.
	 *
	 * @param array $ev       Normalised event.
	 * @param int   $existing Existing post ID.
	 * @param array $run      Run record (collects created venues and terms).
	 * @return int Post ID, 0 on failure.
	 */
	private static function save_event( array $ev, $existing, array &$run ) {
		$postarr = array(
			'post_type'    => Post_Types::EVENT,
			'post_title'   => $ev['title'],
			'post_content' => $ev['description'],
		);
		if ( $existing ) {
			$postarr['ID'] = $existing;
			$id            = wp_update_post( wp_slash( $postarr ), true );
		} else {
			$postarr['post_status'] = 'publish';
			$id                     = wp_insert_post( wp_slash( $postarr ), true );
		}
		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}
		update_post_meta( $id, self::UID_KEY, $ev['uid'] );
		update_post_meta( $id, '_evwr_start', $ev['start'] );
		update_post_meta( $id, '_evwr_end', $ev['end'] );
		update_post_meta( $id, '_evwr_all_day', $ev['all_day'] ? 1 : 0 );
		update_post_meta( $id, '_evwr_timezone', $ev['zone'] );
		update_post_meta( $id, '_evwr_status', 'scheduled' );
		update_post_meta( $id, '_evwr_website', $ev['url'] );
		update_post_meta( $id, '_evwr_recurrence', $ev['rule'] ? Recurrence::sanitize_json( $ev['rule'] ) : '' );

		if ( '' !== $ev['location'] ) {
			$venue_id = self::find_venue( $ev['location'] );
			if ( ! $venue_id ) {
				$venue_id = wp_insert_post(
					wp_slash(
						array(
							'post_type'   => Post_Types::VENUE,
							'post_status' => 'publish',
							'post_title'  => $ev['location'],
						)
					)
				);
				if ( $venue_id && ! is_wp_error( $venue_id ) ) {
					$run['venues'][] = (int) $venue_id;
					if ( $ev['geo'] ) {
						update_post_meta( $venue_id, '_evwr_lat', $ev['geo'][0] );
						update_post_meta( $venue_id, '_evwr_lng', $ev['geo'][1] );
					}
				} else {
					$venue_id = 0;
				}
			}
			update_post_meta( $id, '_evwr_venue_id', (int) $venue_id );
		}
		if ( $ev['categories'] ) {
			$term_ids = array();
			foreach ( $ev['categories'] as $name ) {
				$term = term_exists( $name, Post_Types::CATEGORY );
				if ( ! $term ) {
					$term = wp_insert_term( $name, Post_Types::CATEGORY );
					if ( ! is_wp_error( $term ) ) {
						$run['terms'][] = (int) $term['term_id'];
					}
				}
				if ( $term && ! is_wp_error( $term ) ) {
					$term_ids[] = (int) ( is_array( $term ) ? $term['term_id'] : $term );
				}
			}
			wp_set_object_terms( $id, $term_ids, Post_Types::CATEGORY );
		}
		Occurrences::sync( $id );
		return (int) $id;
	}

	/* ---------------------------------------------------------------------
	 * Runs and undo
	 * ------------------------------------------------------------------ */

	/**
	 * Remember a run (the last few) so it can be shown and undone.
	 *
	 * @param array $run Run.
	 */
	private static function remember_run( array $run ) {
		$runs = get_option( self::RUNS, array() );
		$runs = is_array( $runs ) ? $runs : array();
		$runs[ $run['id'] ] = $run;
		$runs               = array_slice( $runs, -self::KEEP_RUNS, null, true );
		update_option( self::RUNS, $runs, false );
	}

	/**
	 * A remembered run.
	 *
	 * @param string $id Run ID.
	 * @return array|null
	 */
	public static function get_run( $id ) {
		$runs = get_option( self::RUNS, array() );
		return is_array( $runs ) && isset( $runs[ $id ] ) ? $runs[ $id ] : null;
	}

	/**
	 * Undo a run: trash the events it created, and the venues and categories it created when nothing else uses them.
	 * Events that a later import only updated are left alone.
	 *
	 * @param string $id Run ID.
	 * @return array|\WP_Error { trashed, venues, terms }
	 */
	public static function undo( $id ) {
		$run = self::get_run( $id );
		if ( ! $run ) {
			return new \WP_Error( 'evwr_ics_run', __( 'That import is no longer known.', 'eventwright' ) );
		}
		if ( ! empty( $run['undone'] ) ) {
			return new \WP_Error( 'evwr_ics_undone', __( 'That import was already undone.', 'eventwright' ) );
		}
		$out = array(
			'trashed' => 0,
			'venues'  => 0,
			'terms'   => 0,
		);
		foreach ( $run['created'] as $event_id ) {
			$p = get_post( $event_id );
			if ( $p && Post_Types::EVENT === $p->post_type && 'trash' !== $p->post_status && wp_trash_post( $event_id ) ) {
				++$out['trashed'];
			}
		}
		foreach ( $run['venues'] as $venue_id ) {
			$p = get_post( $venue_id );
			if ( ! $p || Post_Types::VENUE !== $p->post_type || 'trash' === $p->post_status ) {
				continue;
			}
			$used = get_posts(
				array(
					'post_type'      => Post_Types::EVENT,
					'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_key'       => '_evwr_venue_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => (string) $venue_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
			if ( ! $used && wp_trash_post( $venue_id ) ) {
				++$out['venues'];
			}
		}
		foreach ( $run['terms'] as $term_id ) {
			$used = get_posts(
				array(
					'post_type'      => Post_Types::EVENT,
					'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
						array(
							'taxonomy' => Post_Types::CATEGORY,
							'terms'    => array( (int) $term_id ),
						),
					),
				)
			);
			if ( ! $used && term_exists( (int) $term_id, Post_Types::CATEGORY ) && ! is_wp_error( wp_delete_term( (int) $term_id, Post_Types::CATEGORY ) ) ) {
				++$out['terms'];
			}
		}
		$run['undone'] = true;
		self::remember_run( $run );
		wp_cache_set( 'last_changed', microtime(), 'eventwright' );
		return $out;
	}
}
