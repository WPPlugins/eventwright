<?php
/**
 * Recurrence rules: storage, expansion, description, RRULE parsing.
 *
 * A rule is stored as JSON in the `_evwr_recurrence` meta:
 * {
 *   "freq": "none|daily|weekly|monthly|yearly",
 *   "interval": 1,
 *   "byday": ["MO","WE"],            // weekly
 *   "monthly": "day|nth",            // monthly
 *   "nth": 2, "nth_day": "TU",       // monthly nth: 1..4 or -1 (last)
 *   "end": "never|until|count",
 *   "until": "2027-06-01", "count": 10,
 *   "rdates": [{"start":"Y-m-d H:i:s","end":"Y-m-d H:i:s"}],  // extra dates
 *   "exdates": ["Y-m-d"]                                       // skipped dates
 * }
 *
 * @package Eventwright
 */

namespace Eventwright;

defined( 'ABSPATH' ) || exit;

/**
 * Recurrence helpers.
 */
class Recurrence {

	const DAYS        = array( 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' );
	const MAX_ROWS    = 1000;
	const HORIZON_DAYS = 730;

	/**
	 * Empty rule.
	 *
	 * @return array
	 */
	public static function empty_rule() {
		return array(
			'freq'     => 'none',
			'interval' => 1,
			'byday'    => array(),
			'monthly'  => 'day',
			'nth'      => 1,
			'nth_day'  => 'MO',
			'end'      => 'never',
			'until'    => '',
			'count'    => 0,
			'rdates'   => array(),
			'exdates'  => array(),
		);
	}

	/**
	 * Normalise a rule array.
	 *
	 * @param mixed $rule Raw rule (array or JSON string).
	 * @return array
	 */
	public static function normalize( $rule ) {
		if ( is_string( $rule ) ) {
			$rule = '' === $rule ? array() : json_decode( $rule, true );
		}
		$rule = is_array( $rule ) ? $rule : array();
		$out  = self::empty_rule();

		if ( isset( $rule['freq'] ) && in_array( $rule['freq'], array( 'none', 'daily', 'weekly', 'monthly', 'yearly' ), true ) ) {
			$out['freq'] = $rule['freq'];
		}
		$out['interval'] = isset( $rule['interval'] ) ? max( 1, min( 99, absint( $rule['interval'] ) ) ) : 1;
		if ( ! empty( $rule['byday'] ) && is_array( $rule['byday'] ) ) {
			$out['byday'] = array_values( array_intersect( self::DAYS, array_map( 'strtoupper', $rule['byday'] ) ) );
		}
		if ( isset( $rule['monthly'] ) && 'nth' === $rule['monthly'] ) {
			$out['monthly'] = 'nth';
		}
		if ( isset( $rule['nth'] ) ) {
			$nth        = (int) $rule['nth'];
			$out['nth'] = in_array( $nth, array( 1, 2, 3, 4, 5, -1 ), true ) ? $nth : 1;
		}
		if ( isset( $rule['nth_day'] ) && in_array( strtoupper( (string) $rule['nth_day'] ), self::DAYS, true ) ) {
			$out['nth_day'] = strtoupper( $rule['nth_day'] );
		}
		if ( isset( $rule['end'] ) && in_array( $rule['end'], array( 'never', 'until', 'count' ), true ) ) {
			$out['end'] = $rule['end'];
		}
		if ( ! empty( $rule['until'] ) ) {
			$until        = eventwright_sanitize_local_datetime( substr( (string) $rule['until'], 0, 10 ) );
			$out['until'] = $until ? substr( $until, 0, 10 ) : '';
		}
		$out['count'] = isset( $rule['count'] ) ? min( self::MAX_ROWS, absint( $rule['count'] ) ) : 0;
		if ( 'until' === $out['end'] && ! $out['until'] ) {
			$out['end'] = 'never';
		}
		if ( 'count' === $out['end'] && ! $out['count'] ) {
			$out['end'] = 'never';
		}
		if ( ! empty( $rule['rdates'] ) && is_array( $rule['rdates'] ) ) {
			foreach ( $rule['rdates'] as $rd ) {
				$start = isset( $rd['start'] ) ? eventwright_sanitize_local_datetime( $rd['start'] ) : '';
				$end   = isset( $rd['end'] ) ? eventwright_sanitize_local_datetime( $rd['end'] ) : '';
				if ( $start ) {
					$out['rdates'][] = array(
						'start' => $start,
						'end'   => $end && $end >= $start ? $end : $start,
					);
				}
				if ( count( $out['rdates'] ) >= self::MAX_ROWS ) {
					break;
				}
			}
		}
		if ( ! empty( $rule['exdates'] ) && is_array( $rule['exdates'] ) ) {
			foreach ( $rule['exdates'] as $ex ) {
				$d = eventwright_sanitize_local_datetime( substr( (string) $ex, 0, 10 ) );
				if ( $d ) {
					$out['exdates'][] = substr( $d, 0, 10 );
				}
			}
			$out['exdates'] = array_values( array_unique( $out['exdates'] ) );
		}
		return $out;
	}

	/**
	 * Sanitise for meta storage: returns JSON, or '' for "does not repeat".
	 *
	 * @param mixed $value Raw.
	 * @return string
	 */
	public static function sanitize_json( $value ) {
		$rule = self::normalize( $value );
		if ( 'none' === $rule['freq'] && ! $rule['rdates'] && ! $rule['exdates'] ) {
			return '';
		}
		return wp_json_encode( $rule );
	}

	/**
	 * Rule of an event.
	 *
	 * @param int $event_id Event.
	 * @return array
	 */
	public static function get_rule( $event_id ) {
		return self::normalize( (string) get_post_meta( $event_id, '_evwr_recurrence', true ) );
	}

	/**
	 * Whether an event has more than one date.
	 *
	 * @param int $event_id Event.
	 * @return bool
	 */
	public static function is_recurring( $event_id ) {
		$rule = self::get_rule( $event_id );
		return 'none' !== $rule['freq'] || ! empty( $rule['rdates'] );
	}

	/**
	 * Expand a rule into occurrences.
	 *
	 * Times are wall-clock times in the event timezone, so a 7pm weekly event stays at 7pm across daylight saving changes.
	 *
	 * @param string $start      Local start 'Y-m-d H:i:s'.
	 * @param string $end        Local end 'Y-m-d H:i:s'.
	 * @param array  $rule       Normalised rule.
	 * @param string $window_end Last date to generate for open-ended rules 'Y-m-d' ('' = today + horizon).
	 * @return array List of ['start' => ..., 'end' => ...] sorted by start.
	 */
	public static function expand( $start, $end, array $rule, $window_end = '' ) {
		$start = eventwright_sanitize_local_datetime( $start );
		if ( ! $start ) {
			return array();
		}
		$end = eventwright_sanitize_local_datetime( $end );
		if ( ! $end || $end < $start ) {
			$end = $start;
		}
		$utc      = new \DateTimeZone( 'UTC' );
		$first    = new \DateTimeImmutable( $start, $utc );
		$duration = strtotime( $end . ' UTC' ) - strtotime( $start . ' UTC' );
		$time     = $first->format( 'H:i:s' );

		if ( ! $window_end ) {
			$window_end = gmdate( 'Y-m-d', time() + self::HORIZON_DAYS * DAY_IN_SECONDS );
		}
		$limit_date = $window_end;
		if ( 'until' === $rule['end'] && $rule['until'] ) {
			$limit_date = $rule['until'];
		} elseif ( 'count' === $rule['end'] && $rule['count'] ) {
			$limit_date = '9999-12-31'; // The count bounds the series.
		}
		$max_count = 'count' === $rule['end'] && $rule['count'] ? $rule['count'] : self::MAX_ROWS;

		$dates = array();
		if ( 'none' === $rule['freq'] ) {
			$dates[] = $first->format( 'Y-m-d' );
		} else {
			$dates = self::generate_dates( $first, $rule, $limit_date, $max_count );
		}

		$out = array();
		foreach ( $dates as $date ) {
			$s                 = $date . ' ' . $time;
			$out[ $s ]         = array(
				'start' => $s,
				'end'   => gmdate( 'Y-m-d H:i:s', strtotime( $s . ' UTC' ) + $duration ),
			);
		}
		foreach ( $rule['rdates'] as $rd ) {
			$out[ $rd['start'] ] = $rd;
		}
		if ( $rule['exdates'] ) {
			$ex = array_flip( $rule['exdates'] );
			foreach ( $out as $k => $occ ) {
				if ( isset( $ex[ substr( $occ['start'], 0, 10 ) ] ) ) {
					unset( $out[ $k ] );
				}
			}
		}
		ksort( $out );
		return array_slice( array_values( $out ), 0, self::MAX_ROWS );
	}

	/**
	 * Dates (Y-m-d) produced by a repeating rule.
	 *
	 * @param \DateTimeImmutable $first      First occurrence (UTC-labelled wall clock).
	 * @param array              $rule       Rule.
	 * @param string             $limit_date Last allowed date.
	 * @param int                $max_count  Maximum dates.
	 * @return string[]
	 */
	private static function generate_dates( \DateTimeImmutable $first, array $rule, $limit_date, $max_count ) {
		$dates    = array();
		$interval = $rule['interval'];
		$guard    = 0;
		$start_d  = $first->format( 'Y-m-d' );

		switch ( $rule['freq'] ) {
			case 'daily':
				$d = $first;
				while ( count( $dates ) < $max_count && $guard++ < 20000 ) {
					$ds = $d->format( 'Y-m-d' );
					if ( $ds > $limit_date ) {
						break;
					}
					$dates[] = $ds;
					$d       = $d->modify( '+' . $interval . ' day' );
				}
				break;

			case 'weekly':
				$days = $rule['byday'] ? $rule['byday'] : array( self::DAYS[ (int) $first->format( 'N' ) - 1 ] );
				$nums = array();
				foreach ( $days as $code ) {
					$nums[] = array_search( $code, self::DAYS, true ); // 0 = Monday.
				}
				sort( $nums );
				$week_start = $first->modify( '-' . ( (int) $first->format( 'N' ) - 1 ) . ' day' );
				while ( count( $dates ) < $max_count && $guard++ < 5000 ) {
					foreach ( $nums as $n ) {
						$ds = $week_start->modify( '+' . $n . ' day' )->format( 'Y-m-d' );
						if ( $ds < $start_d ) {
							continue;
						}
						if ( $ds > $limit_date || count( $dates ) >= $max_count ) {
							break 2;
						}
						$dates[] = $ds;
					}
					$week_start = $week_start->modify( '+' . ( 7 * $interval ) . ' day' );
				}
				break;

			case 'monthly':
				$y = (int) $first->format( 'Y' );
				$m = (int) $first->format( 'n' );
				$day = (int) $first->format( 'j' );
				while ( count( $dates ) < $max_count && $guard++ < 2000 ) {
					if ( sprintf( '%04d-%02d-01', $y, $m ) > $limit_date ) {
						break;
					}
					if ( 'nth' === $rule['monthly'] ) {
						$ds = self::nth_weekday( $y, $m, $rule['nth'], $rule['nth_day'] );
					} else {
						$ds = checkdate( $m, $day, $y ) ? sprintf( '%04d-%02d-%02d', $y, $m, $day ) : '';
					}
					if ( $ds && $ds > $limit_date ) {
						break;
					}
					if ( $ds && $ds >= $start_d ) {
						$dates[] = $ds;
					}
					$m += $interval;
					while ( $m > 12 ) {
						$m -= 12;
						++$y;
					}
				}
				break;

			case 'yearly':
				$y   = (int) $first->format( 'Y' );
				$m   = (int) $first->format( 'n' );
				$day = (int) $first->format( 'j' );
				while ( count( $dates ) < $max_count && $guard++ < 500 ) {
					if ( sprintf( '%04d-%02d-%02d', $y, $m, min( $day, 28 ) ) > $limit_date ) {
						break;
					}
					if ( checkdate( $m, $day, $y ) ) {
						$ds = sprintf( '%04d-%02d-%02d', $y, $m, $day );
						if ( $ds > $limit_date ) {
							break;
						}
						$dates[] = $ds;
					}
					$y += $interval;
				}
				break;
		}
		return $dates;
	}

	/**
	 * Date of the nth weekday of a month ('' if it does not exist, e.g. 5th Monday).
	 *
	 * @param int    $y   Year.
	 * @param int    $m   Month.
	 * @param int    $nth 1..5 or -1 for last.
	 * @param string $day MO..SU.
	 * @return string
	 */
	public static function nth_weekday( $y, $m, $nth, $day ) {
		$want = array_search( $day, self::DAYS, true ) + 1; // ISO 1..7.
		if ( -1 === $nth ) {
			$last = (int) gmdate( 't', gmmktime( 0, 0, 0, $m, 1, $y ) );
			$dow  = (int) gmdate( 'N', gmmktime( 0, 0, 0, $m, $last, $y ) );
			$d    = $last - ( ( $dow - $want + 7 ) % 7 );
			return sprintf( '%04d-%02d-%02d', $y, $m, $d );
		}
		$dow = (int) gmdate( 'N', gmmktime( 0, 0, 0, $m, 1, $y ) );
		$d   = 1 + ( ( $want - $dow + 7 ) % 7 ) + 7 * ( $nth - 1 );
		return checkdate( $m, $d, $y ) ? sprintf( '%04d-%02d-%02d', $y, $m, $d ) : '';
	}

	/**
	 * Plain-language description, e.g. "Every week on Tuesday and Thursday, until June 1, 2027".
	 *
	 * @param array  $rule  Rule.
	 * @param string $start Local start (used for defaults).
	 * @return string
	 */
	public static function describe( array $rule, $start = '' ) {
		if ( 'none' === $rule['freq'] ) {
			return $rule['rdates'] ? __( 'On several dates', 'eventwright' ) : '';
		}
		$n = $rule['interval'];
		switch ( $rule['freq'] ) {
			case 'daily':
				/* translators: %d: number of days */
				$text = 1 === $n ? __( 'Every day', 'eventwright' ) : sprintf( _n( 'Every %d day', 'Every %d days', $n, 'eventwright' ), $n );
				break;
			case 'weekly':
				/* translators: %d: number of weeks */
				$text = 1 === $n ? __( 'Every week', 'eventwright' ) : sprintf( _n( 'Every %d week', 'Every %d weeks', $n, 'eventwright' ), $n );
				$days = $rule['byday'];
				if ( ! $days && $start ) {
					$days = array( self::DAYS[ (int) gmdate( 'N', strtotime( $start . ' UTC' ) ) - 1 ] );
				}
				if ( $days ) {
					$names = array_map( array( __CLASS__, 'day_name' ), $days );
					/* translators: 1: "Every week", 2: list of weekdays */
					$text = sprintf( __( '%1$s on %2$s', 'eventwright' ), $text, wp_sprintf_l( '%l', $names ) );
				}
				break;
			case 'monthly':
				/* translators: %d: number of months */
				$text = 1 === $n ? __( 'Every month', 'eventwright' ) : sprintf( _n( 'Every %d month', 'Every %d months', $n, 'eventwright' ), $n );
				if ( 'nth' === $rule['monthly'] ) {
					$ord = array(
						1  => __( 'first', 'eventwright' ),
						2  => __( 'second', 'eventwright' ),
						3  => __( 'third', 'eventwright' ),
						4  => __( 'fourth', 'eventwright' ),
						5  => __( 'fifth', 'eventwright' ),
						-1 => __( 'last', 'eventwright' ),
					);
					/* translators: 1: "Every month", 2: ordinal like "second", 3: weekday */
					$text = sprintf( __( '%1$s on the %2$s %3$s', 'eventwright' ), $text, $ord[ $rule['nth'] ], self::day_name( $rule['nth_day'] ) );
				} elseif ( $start ) {
					/* translators: 1: "Every month", 2: day of month number */
					$text = sprintf( __( '%1$s on day %2$d', 'eventwright' ), $text, (int) substr( $start, 8, 2 ) );
				}
				break;
			case 'yearly':
			default:
				/* translators: %d: number of years */
				$text = 1 === $n ? __( 'Every year', 'eventwright' ) : sprintf( _n( 'Every %d year', 'Every %d years', $n, 'eventwright' ), $n );
				break;
		}
		if ( 'until' === $rule['end'] && $rule['until'] ) {
			/* translators: 1: rule text, 2: date */
			$text = sprintf( __( '%1$s, until %2$s', 'eventwright' ), $text, eventwright_format_local( eventwright_date_format(), $rule['until'] . ' 00:00:00' ) );
		} elseif ( 'count' === $rule['end'] && $rule['count'] ) {
			/* translators: 1: rule text, 2: number of times */
			$text = sprintf( _n( '%1$s, %2$d time', '%1$s, %2$d times', $rule['count'], 'eventwright' ), $text, $rule['count'] );
		}
		return $text;
	}

	/**
	 * Localised weekday name for MO..SU.
	 *
	 * @param string $code Day code.
	 * @return string
	 */
	public static function day_name( $code ) {
		global $wp_locale;
		$idx = array_search( $code, self::DAYS, true );
		$idx = false === $idx ? 0 : ( $idx + 1 ) % 7; // WP_Locale: 0 = Sunday.
		return $wp_locale ? $wp_locale->get_weekday( $idx ) : $code;
	}

	/**
	 * Parse a simple RFC 5545 RRULE into our rule format.
	 *
	 * Supports FREQ, INTERVAL, BYDAY (plain, or one nth weekday for monthly), BYMONTHDAY equal to the start day,
	 * BYSETPOS with a single BYDAY, UNTIL and COUNT. Returns null for anything else so callers can fall back to explicit dates.
	 *
	 * @param string $rrule RRULE value (with or without the "RRULE:" prefix).
	 * @param string $start Local start of the series.
	 * @return array|null
	 */
	public static function parse_rrule( $rrule, $start ) {
		$rrule = trim( preg_replace( '/^RRULE:/i', '', trim( (string) $rrule ) ) );
		if ( '' === $rrule ) {
			return null;
		}
		$parts = array();
		foreach ( explode( ';', $rrule ) as $pair ) {
			if ( false === strpos( $pair, '=' ) ) {
				continue;
			}
			list( $k, $v )             = explode( '=', $pair, 2 );
			$parts[ strtoupper( $k ) ] = strtoupper( trim( $v ) );
		}
		$supported = array( 'FREQ', 'INTERVAL', 'BYDAY', 'BYMONTHDAY', 'BYSETPOS', 'UNTIL', 'COUNT', 'WKST', 'BYMONTH' );
		if ( array_diff( array_keys( $parts ), $supported ) ) {
			return null;
		}
		$rule         = self::empty_rule();
		$freq_map     = array(
			'DAILY'   => 'daily',
			'WEEKLY'  => 'weekly',
			'MONTHLY' => 'monthly',
			'YEARLY'  => 'yearly',
		);
		if ( empty( $parts['FREQ'] ) || ! isset( $freq_map[ $parts['FREQ'] ] ) ) {
			return null;
		}
		$rule['freq']     = $freq_map[ $parts['FREQ'] ];
		$rule['interval'] = isset( $parts['INTERVAL'] ) ? max( 1, (int) $parts['INTERVAL'] ) : 1;
		$start_day        = (int) substr( $start, 8, 2 );
		$start_month      = (int) substr( $start, 5, 2 );

		if ( isset( $parts['BYMONTH'] ) && ( 'yearly' !== $rule['freq'] || (int) $parts['BYMONTH'] !== $start_month ) ) {
			return null;
		}
		if ( isset( $parts['BYMONTHDAY'] ) && ( (int) $parts['BYMONTHDAY'] !== $start_day || ! in_array( $rule['freq'], array( 'monthly', 'yearly' ), true ) ) ) {
			return null;
		}
		if ( isset( $parts['BYDAY'] ) ) {
			$days = explode( ',', $parts['BYDAY'] );
			if ( 'weekly' === $rule['freq'] ) {
				foreach ( $days as $d ) {
					if ( ! in_array( $d, self::DAYS, true ) ) {
						return null;
					}
				}
				$rule['byday'] = $days;
			} elseif ( 'monthly' === $rule['freq'] && 1 === count( $days ) && preg_match( '/^([+-]?\d)?(MO|TU|WE|TH|FR|SA|SU)$/', $days[0], $m ) ) {
				$nth = '' !== $m[1] ? (int) $m[1] : ( isset( $parts['BYSETPOS'] ) ? (int) $parts['BYSETPOS'] : 0 );
				if ( ! in_array( $nth, array( 1, 2, 3, 4, 5, -1 ), true ) ) {
					return null;
				}
				$rule['monthly'] = 'nth';
				$rule['nth']     = $nth;
				$rule['nth_day'] = $m[2];
			} else {
				return null;
			}
		} elseif ( isset( $parts['BYSETPOS'] ) ) {
			return null;
		}
		if ( isset( $parts['COUNT'] ) ) {
			$rule['end']   = 'count';
			$rule['count'] = max( 1, (int) $parts['COUNT'] );
		} elseif ( isset( $parts['UNTIL'] ) && preg_match( '/^(\d{4})(\d{2})(\d{2})/', $parts['UNTIL'], $m ) ) {
			$rule['end']   = 'until';
			$rule['until'] = $m[1] . '-' . $m[2] . '-' . $m[3];
		}
		return self::normalize( $rule );
	}
}
