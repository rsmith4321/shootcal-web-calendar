<?php
/**
 * Minimal iCalendar (RFC 5545) parser, scoped to what we need to display busy days.
 *
 * Handles:
 *   - VEVENT blocks
 *   - DTSTART / DTEND with TZID, UTC ("Z"), or VALUE=DATE (all-day)
 *   - Line unfolding (RFC 5545 §3.1)
 *   - STATUS:CANCELLED  -> skip
 *   - TRANSP:TRANSPARENT -> skip (event marks user as free, not busy)
 *   - RRULE expansion for the common subset (FREQ=DAILY|WEEKLY|MONTHLY|YEARLY,
 *     INTERVAL, COUNT, UNTIL, weekly BYDAY) with EXDATE exclusions, bounded to a
 *     forward horizon. Feeds that pre-expand recurrence (e.g. Google) are
 *     unaffected; this is what makes recurring events from feeds that DON'T
 *     pre-expand (Apple, Outlook) show on every occurrence instead of just once.
 *
 * Intentionally does NOT handle:
 *   - Advanced RRULE parts (BYMONTHDAY, BYSETPOS, ordinal BYDAY like 2MO, BYMONTH,
 *     etc.) — an event using those keeps its single base instance rather than
 *     risk rendering a wrong recurrence.
 *   - VTODO / VJOURNAL / VFREEBUSY / VALARM / VTIMEZONE component bodies
 *     (we trust the system tz database to resolve TZIDs).
 *
 * @package ShootCalWebCalendar
 */

declare( strict_types=1 );

namespace ShootCalWebCalendar;

defined( 'ABSPATH' ) || exit;

class ICal_Parser {

	/** Safety net on work inside the requested window, never on series history. */
	private const MAX_ITERATIONS = 20000;

	/** Common Windows/Exchange TZID names mapped to canonical IANA identifiers. */
	private const WINDOWS_TIMEZONES = array(
		'Dateline Standard Time'          => 'Etc/GMT+12',
		'UTC-11'                          => 'Etc/GMT+11',
		'Aleutian Standard Time'          => 'America/Adak',
		'Hawaiian Standard Time'          => 'Pacific/Honolulu',
		'Alaskan Standard Time'           => 'America/Anchorage',
		'Pacific Standard Time'           => 'America/Los_Angeles',
		'Pacific Standard Time (Mexico)'  => 'America/Tijuana',
		'US Mountain Standard Time'       => 'America/Phoenix',
		'Mountain Standard Time'          => 'America/Denver',
		'Mountain Standard Time (Mexico)' => 'America/Mazatlan',
		'Central America Standard Time'   => 'America/Guatemala',
		'Central Standard Time'           => 'America/Chicago',
		'Central Standard Time (Mexico)'  => 'America/Mexico_City',
		'Canada Central Standard Time'    => 'America/Regina',
		'SA Pacific Standard Time'        => 'America/Bogota',
		'Eastern Standard Time'           => 'America/New_York',
		'Eastern Standard Time (Mexico)'  => 'America/Cancun',
		'US Eastern Standard Time'        => 'America/Indiana/Indianapolis',
		'Atlantic Standard Time'          => 'America/Halifax',
		'Newfoundland Standard Time'      => 'America/St_Johns',
		'E. South America Standard Time'  => 'America/Sao_Paulo',
		'Argentina Standard Time'         => 'America/Argentina/Buenos_Aires',
		'Greenland Standard Time'         => 'America/Godthab',
		'UTC'                             => 'UTC',
		'GMT Standard Time'               => 'Europe/London',
		'Greenwich Standard Time'         => 'Atlantic/Reykjavik',
		'W. Europe Standard Time'         => 'Europe/Berlin',
		'Central Europe Standard Time'    => 'Europe/Budapest',
		'Romance Standard Time'           => 'Europe/Paris',
		'Central European Standard Time'  => 'Europe/Warsaw',
		'W. Central Africa Standard Time' => 'Africa/Lagos',
		'GTB Standard Time'               => 'Europe/Bucharest',
		'FLE Standard Time'               => 'Europe/Kiev',
		'Israel Standard Time'            => 'Asia/Jerusalem',
		'South Africa Standard Time'      => 'Africa/Johannesburg',
		'Egypt Standard Time'             => 'Africa/Cairo',
		'Turkey Standard Time'            => 'Europe/Istanbul',
		'Arab Standard Time'              => 'Asia/Riyadh',
		'Russian Standard Time'           => 'Europe/Moscow',
		'Arabian Standard Time'           => 'Asia/Dubai',
		'India Standard Time'             => 'Asia/Kolkata',
		'SE Asia Standard Time'           => 'Asia/Bangkok',
		'China Standard Time'             => 'Asia/Shanghai',
		'Singapore Standard Time'         => 'Asia/Singapore',
		'Taipei Standard Time'            => 'Asia/Taipei',
		'W. Australia Standard Time'      => 'Australia/Perth',
		'Tokyo Standard Time'             => 'Asia/Tokyo',
		'Korea Standard Time'             => 'Asia/Seoul',
		'Cen. Australia Standard Time'    => 'Australia/Adelaide',
		'AUS Central Standard Time'       => 'Australia/Darwin',
		'E. Australia Standard Time'      => 'Australia/Brisbane',
		'AUS Eastern Standard Time'       => 'Australia/Sydney',
		'Tasmania Standard Time'          => 'Australia/Hobart',
		'New Zealand Standard Time'       => 'Pacific/Auckland',
	);

	/** Default timezone for floating times and unknown TZIDs during a parse call. */
	private ?\DateTimeZone $default_tz = null;

	/**
	 * Parse iCal text into a flat array of Event objects.
	 *
	 * @param string $ical Raw iCal text.
	 * @param \DateTimeImmutable|null $window_start First displayed day (inclusive).
	 * @param \DateTimeImmutable|null $window_end First day after the display window.
	 * @param \DateTimeZone|null $default_tz Optional fallback timezone for floating/unknown TZIDs.
	 * @return Event[]
	 */
	public function parse(
		string $ical,
		?\DateTimeImmutable $window_start = null,
		?\DateTimeImmutable $window_end = null,
		?\DateTimeZone $default_tz = null
	): array {
		$this->default_tz = $default_tz;
		try {
			$lines      = $this->unfold_lines( $ical );
			$components = array();

			$in_event     = false;
			$nested_depth = 0;
			$current      = array();

			foreach ( $lines as $line ) {
				if ( 'BEGIN:VEVENT' === $line ) {
					$in_event     = true;
					$nested_depth = 0;
					$current      = array();
					continue;
				}
				if ( 'END:VEVENT' === $line ) {
					$in_event     = false;
					$nested_depth = 0;
					$components[] = $current;
					$current      = array();
					continue;
				}
				if ( ! $in_event ) {
					continue;
				}
				if ( str_starts_with( $line, 'BEGIN:' ) ) {
					++$nested_depth;
					continue;
				}
				if ( str_starts_with( $line, 'END:' ) ) {
					if ( $nested_depth > 0 ) {
						--$nested_depth;
					}
					continue;
				}
				if ( $nested_depth > 0 ) {
					continue;
				}

				$prop = $this->parse_property( $line );
				if ( null === $prop ) {
					continue;
				}
				// EXDATE can legitimately repeat within one VEVENT, and a single line
				// can carry a comma-separated list; accumulate every one (recurrence
				// exclusion needs them all) instead of keeping only the first.
				if ( 'EXDATE' === $prop['name'] ) {
					$current['__EXDATE'][] = $prop;
					continue;
				}
				// Keep the first occurrence of each other property (DTSTART/DTEND/RRULE etc).
				if ( ! isset( $current[ $prop['name'] ] ) ) {
					$current[ $prop['name'] ] = $prop;
				}
			}

			// Index exceptions before expanding masters: providers may serialize a
			// detached cancellation/replacement before or after its master.
			$exceptions = array();
			$masters    = array();
			foreach ( $components as $props ) {
				$uid = $this->component_uid( $props );
				if ( '' === $uid ) {
					continue;
				}
				if ( isset( $props['RECURRENCE-ID'] ) ) {
					$info = $this->parse_datetime( $props['RECURRENCE-ID'] );
					if ( null !== $info ) {
						$exceptions[ $uid ][ $this->occurrence_key( $info['dt'], $info['all_day'] ) ] = true;
					}
				} else {
					$masters[ $uid ] = $props;
				}
			}

			$events = array();
			foreach ( $components as $props ) {
				$uid = $this->component_uid( $props );
				if ( isset( $props['RECURRENCE-ID'] ) ) {
					$base = $this->build_exception( $props, $masters[ $uid ] ?? null );
					if ( null !== $base ) {
						$events[] = $base;
					}
					continue;
				}
				foreach ( $this->build_events( $props, $window_start, $window_end ) as $built ) {
					if ( ! isset( $exceptions[ $uid ][ $this->occurrence_key( $built->start, $built->all_day ) ] ) ) {
						$events[] = $built;
					}
				}
			}
			return $events;
		} finally {
			$this->default_tz = null;
		}
	}

	/** UID is case-sensitive RFC TEXT; equivalent escaped spellings identify one series. */
	private function component_uid( array $props ): string {
		return isset( $props['UID'] ) ? $this->unescape_text( (string) $props['UID']['value'] ) : '';
	}

	/** DATE values float; DATE-TIME identifiers compare by absolute instant. */
	private function occurrence_key( \DateTimeImmutable $start, bool $all_day ): string {
		return $all_day ? 'D:' . $start->format( 'Ymd' ) : 'T:' . $start->format( 'U' );
	}

	/** Build a detached replacement, inheriting master metadata and duration. */
	private function build_exception( array $props, ?array $master ): ?Event {
		$duration = null;
		if ( null !== $master ) {
			// Busy/free state must not prevent reading the master's duration: an
			// opaque exception may override a transparent master.
			$duration_props = $master;
			unset( $duration_props['STATUS'], $duration_props['TRANSP'] );
			$base = $this->build_base_event( $duration_props );
			if ( null !== $base ) {
				$duration = $this->recurring_duration( $base, $duration_props );
			}
			// Absolute master dates and recurrence rules do not belong to a
			// moved instance. Explicit DTEND/DURATION on the exception wins.
			unset( $master['DTSTART'], $master['DTEND'], $master['DURATION'], $master['RRULE'], $master['__EXDATE'] );
			$props = array_replace( $master, $props );
		}
		// Sparse cancellations/free overrides need no DTSTART. For a sparse
		// busy override, RECURRENCE-ID itself supplies the unchanged start.
		if ( ! isset( $props['DTSTART'] ) ) {
			$props['DTSTART'] = $props['RECURRENCE-ID'];
		}
		return $this->build_base_event( $props, $duration );
	}

	/**
	 * RFC 5545 §3.1 line unfolding: continuation lines start with a single
	 * space or tab; strip that and append to the previous line.
	 *
	 * @return string[]
	 */
	private function unfold_lines( string $ical ): array {
		$raw = preg_split( '/\R/', $ical );
		if ( false === $raw ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $line ) {
			if ( '' === $line ) {
				continue;
			}
			if ( ( "\t" === $line[0] || ' ' === $line[0] ) && ! empty( $out ) ) {
				$out[ count( $out ) - 1 ] .= substr( $line, 1 );
				continue;
			}
			$out[] = $line;
		}
		return $out;
	}

	/**
	 * Parse one content line into name + params + value.
	 *
	 * @return array{name: string, params: array<string,string>, value: string}|null
	 */
	private function parse_property( string $line ): ?array {
		$colon     = false;
		$in_quotes = false;
		$len       = strlen( $line );
		for ( $i = 0; $i < $len; ++$i ) {
			$ch = $line[ $i ];
			if ( '"' === $ch ) {
				$in_quotes = ! $in_quotes;
			} elseif ( ':' === $ch && ! $in_quotes ) {
				$colon = $i;
				break;
			}
		}
		if ( false === $colon ) {
			return null;
		}
		$head  = substr( $line, 0, $colon );
		$value = substr( $line, $colon + 1 );

		// Split parameters on unquoted semicolons so quoted values containing ';' survive.
		$parts     = array();
		$seg_start = 0;
		$in_quotes = false;
		$head_len  = strlen( $head );
		for ( $i = 0; $i < $head_len; ++$i ) {
			$ch = $head[ $i ];
			if ( '"' === $ch ) {
				$in_quotes = ! $in_quotes;
			} elseif ( ';' === $ch && ! $in_quotes ) {
				$parts[]   = substr( $head, $seg_start, $i - $seg_start );
				$seg_start = $i + 1;
			}
		}
		$parts[] = substr( $head, $seg_start );

		$name   = strtoupper( array_shift( $parts ) );
		$params = array();
		foreach ( $parts as $p ) {
			$eq = strpos( $p, '=' );
			if ( false === $eq ) {
				continue;
			}
			$params[ strtoupper( substr( $p, 0, $eq ) ) ] = trim( substr( $p, $eq + 1 ), '"' );
		}

		return array(
			'name'   => $name,
			'params' => $params,
			'value'  => $value,
		);
	}

	/**
	 * Build the event(s) a VEVENT produces. Without an RRULE that's one event;
	 * with a supported RRULE it's the expanded occurrences within a bounded
	 * forward horizon. Unsupported rules fall back to the single base instance
	 * (never worse than before recurrence support existed).
	 *
	 * @param array<string, mixed> $props
	 * @return Event[]
	 */
	private function build_events( array $props, ?\DateTimeImmutable $window_start = null, ?\DateTimeImmutable $window_end = null ): array {
		$base = $this->build_base_event( $props );
		if ( null === $base ) {
			return array();
		}
		// A modified single instance (RECURRENCE-ID) is a concrete one-off, not a
		// recurrence master — never expand it.
		if ( ! isset( $props['RRULE'] ) || isset( $props['RECURRENCE-ID'] ) ) {
			return array( $base );
		}
		$expanded = $this->expand_recurrence( $base, (string) $props['RRULE']['value'], $props, $window_start, $window_end );
		if ( null === $expanded ) {
			return array( $base ); // unsupported rule: at least the first instance
		}
		return $expanded;
	}

	/**
	 * Convert a collected property bag into the single base Event, or null if it
	 * should be skipped.
	 *
	 * @param array<string, array{name:string,params:array<string,string>,value:string}> $props
	 */
	private function build_base_event( array $props, \DateInterval|int|null $inherited_duration = null ): ?Event {
		if ( ! isset( $props['DTSTART'] ) ) {
			return null;
		}

		// Skip cancelled events.
		if ( isset( $props['STATUS'] ) && 'CANCELLED' === strtoupper( $props['STATUS']['value'] ) ) {
			return null;
		}
		// Skip events the user has marked transparent (= "free" / does not block time).
		if ( isset( $props['TRANSP'] ) && 'TRANSPARENT' === strtoupper( $props['TRANSP']['value'] ) ) {
			return null;
		}

		$start_info = $this->parse_datetime( $props['DTSTART'] );
		if ( null === $start_info ) {
			return null;
		}

		if ( isset( $props['DTEND'] ) ) {
			$end_info = $this->parse_datetime( $props['DTEND'] );
		} elseif ( isset( $props['DURATION'] ) ) {
			$end_info = $this->apply_duration( $start_info, $props['DURATION']['value'] );
		} elseif ( null !== $inherited_duration ) {
			$end_info = array( 'dt' => $this->end_after( $start_info['dt'], $inherited_duration ), 'all_day' => $start_info['all_day'] );
		} else {
			// Per RFC 5545: no DTEND/DURATION on a DATE-only event means 1 day; on a
			// DATE-TIME event it means a zero-length instant. Both are fine to compute below.
			if ( $start_info['all_day'] ) {
				$end_info = array(
					'dt'      => $start_info['dt']->modify( '+1 day' ),
					'all_day' => true,
				);
			} else {
				$end_info = $start_info;
			}
		}

		if ( null === $end_info ) {
			return null;
		}

		// SUMMARY (the event title) is kept for full-calendar display mode only.
		// Availability mode ignores it, so this never weakens the privacy default.
		$summary = isset( $props['SUMMARY'] ) ? $this->unescape_text( (string) $props['SUMMARY']['value'] ) : null;

		return new Event(
			$start_info['dt'],
			$end_info['dt'],
			$start_info['all_day'],
			$summary
		);
	}

	/**
	 * Unescape an RFC 5545 TEXT value (e.g. SUMMARY): backslash-escaped
	 * commas, semicolons, newlines, and backslashes.
	 */
	private function unescape_text( string $value ): string {
		return strtr(
			$value,
			array(
				'\\\\' => '\\',
				'\\N'  => "\n",
				'\\n'  => "\n",
				'\\,'  => ',',
				'\\;'  => ';',
			)
		);
	}

	/**
	 * Parse a DTSTART/DTEND property into a DateTimeImmutable plus all-day flag.
	 *
	 * @param array{name:string,params:array<string,string>,value:string} $prop
	 * @return array{dt: \DateTimeImmutable, all_day: bool}|null
	 */
	private function parse_datetime( array $prop ): ?array {
		$value      = trim( $prop['value'] );
		$value_type = isset( $prop['params']['VALUE'] ) ? strtoupper( $prop['params']['VALUE'] ) : '';
		$tzid       = $prop['params']['TZID'] ?? '';

		// All-day (date only).
		if ( 'DATE' === $value_type || preg_match( '/^\d{8}$/', $value ) ) {
			$dt = \DateTimeImmutable::createFromFormat( '!Ymd', $value, new \DateTimeZone( 'UTC' ) );
			if ( false === $dt ) {
				return null;
			}
			return array( 'dt' => $dt, 'all_day' => true );
		}

		// UTC date-time (trailing Z).
		if ( 'Z' === substr( $value, -1 ) ) {
			$dt = \DateTimeImmutable::createFromFormat( 'Ymd\THis\Z', $value, new \DateTimeZone( 'UTC' ) );
			if ( false === $dt ) {
				return null;
			}
			return array( 'dt' => $dt, 'all_day' => false );
		}

		// Local time with explicit TZID, or floating local time.
		$tz = $this->resolve_timezone( $tzid );
		$dt = \DateTimeImmutable::createFromFormat( 'Ymd\THis', $value, $tz );
		if ( false === $dt ) {
			return null;
		}
		return array( 'dt' => $dt, 'all_day' => false );
	}

	/**
	 * Apply an RFC 5545 DURATION string to a start datetime.
	 * Supports the subset Google emits: PT#H#M#S and P#D etc.
	 *
	 * @param array{dt: \DateTimeImmutable, all_day: bool} $start
	 * @return array{dt: \DateTimeImmutable, all_day: bool}|null
	 */
	private function apply_duration( array $start, string $duration ): ?array {
		$interval = $this->parse_duration( $duration );
		if ( null === $interval ) {
			return null;
		}
		return array( 'dt' => $start['dt']->add( $interval ), 'all_day' => $start['all_day'] );
	}

	private function parse_duration( string $duration ): ?\DateInterval {
		// A leading sign is not part of the ISO-8601 duration grammar that
		// DateInterval accepts, so strip BOTH '+'/'-' before constructing and
		// re-apply the sign via ->invert. (Previously only '+' was stripped, so
		// any negative duration threw and the event was silently dropped.)
		$duration = trim( $duration );
		$negative = str_starts_with( $duration, '-' );
		try {
			$interval = new \DateInterval( ltrim( $duration, '+-' ) );
		} catch ( \Exception $e ) {
			return null;
		}
		if ( $negative ) {
			$interval->invert = 1;
		}
		return $interval;
	}

	/** A timed DTEND measures elapsed seconds. DURATION preserves its original day/hour units. */
	private function recurring_duration( Event $base, array $props ): \DateInterval|int {
		if ( $base->all_day ) {
			return $base->start->diff( $base->end );
		}
		if ( ! isset( $props['DTEND'] ) && isset( $props['DURATION'] ) ) {
			$duration = $this->parse_duration( $props['DURATION']['value'] );
			if ( null !== $duration ) {
				return $duration;
			}
		}
		return $base->end->getTimestamp() - $base->start->getTimestamp();
	}

	private function end_after( \DateTimeImmutable $start, \DateInterval|int $duration ): \DateTimeImmutable {
		return is_int( $duration ) ? $start->setTimestamp( $start->getTimestamp() + $duration ) : $start->add( $duration );
	}

	private function resolve_timezone( string $tzid ): \DateTimeZone {
		$fallback = $this->default_tz ?? wp_timezone();
		$tzid     = trim( $tzid );
		if ( '' === $tzid ) {
			return $fallback;
		}
		if ( isset( self::WINDOWS_TIMEZONES[ $tzid ] ) ) {
			$tzid = self::WINDOWS_TIMEZONES[ $tzid ];
		}
		try {
			return new \DateTimeZone( $tzid );
		} catch ( \Exception $e ) {
			return $fallback;
		}
	}

	// === Recurrence expansion ================================================

	/**
	 * Expand a supported RRULE into concrete Event occurrences, bounded by a
	 * forward horizon so an open-ended rule can't expand forever. Returns null
	 * when the rule uses features we don't implement (caller falls back to the
	 * single base instance).
	 *
	 * @param array<string, mixed> $props
	 * @return Event[]|null
	 */
	private function expand_recurrence( Event $base, string $rrule, array $props, ?\DateTimeImmutable $window_start = null, ?\DateTimeImmutable $window_end = null ): ?array {
		$rule = $this->parse_rrule( $rrule, $base->start->getTimezone() );
		if ( null === $rule ) {
			return null;
		}

		$tz       = $base->start->getTimezone();
		$duration = $this->recurring_duration( $base, $props );
		$exdates  = $this->collect_exdate_keys( $props, $base->all_day, $tz );

		// The caller supplies the real rendered window, including adjacent-month
		// cells. Keep the previous default horizon for existing parser callers.
		$now     = new \DateTimeImmutable( 'now', $tz );
		$horizon = $window_end ?? $now->modify( '+37 months' );
		$floor   = $window_start ?? $now->modify( 'first day of this month' )->modify( '-1 month' )->setTime( 0, 0, 0 );
		if ( $base->all_day ) {
			// DATE values float: a display-zone midnight means that DATE, not the
			// UTC instant on the preceding/following day.
			$floor   = new \DateTimeImmutable( $floor->format( 'Y-m-d' ), $tz );
			$horizon = new \DateTimeImmutable( $horizon->format( 'Y-m-d' ), $tz );
		}
		if ( $horizon <= $floor ) {
			return array();
		}
		// Include occurrences that START before the window but still overlap it.
		$search_floor = is_int( $duration )
			? ( $duration > 0 ? $floor->setTimestamp( $floor->getTimestamp() - $duration ) : $floor )
			: ( $duration->invert ? $floor : $floor->sub( $duration ) );
		$search_floor = $search_floor->modify( '-2 days' );

		$starts = $this->generate_starts( $base->start, $rule, $search_floor, $horizon );

		$out = array();
		foreach ( $starts as $start ) {
			$end = $this->end_after( $start, $duration );
			if ( $start >= $horizon
				|| ( $end <= $floor && $start != $end )
				|| ( $start == $end && $start < $floor ) ) {
				continue;
			}
			$key = $this->occurrence_key( $start, $base->all_day );
			// EXDATE-excluded occurrences are dropped here (they still counted
			// toward COUNT in generate_starts, per RFC 5545).
			if ( isset( $exdates[ $key ] ) ) {
				continue;
			}
			$out[] = new Event( $start, $end, $base->all_day, $base->summary );
		}
		return $out;
	}

	/**
	 * Parse the supported subset of an RRULE value into a normalized array, or
	 * null if it uses an unsupported feature.
	 *
	 * @return array{freq:string,interval:int,count:?int,until:?\DateTimeImmutable,byday:string[],wkst:int}|null
	 */
	private function parse_rrule( string $rrule, ?\DateTimeZone $local_tz = null ): ?array {
		$parts = array();
		foreach ( explode( ';', $rrule ) as $seg ) {
			$eq = strpos( $seg, '=' );
			if ( false === $eq ) {
				continue;
			}
			$parts[ strtoupper( substr( $seg, 0, $eq ) ) ] = substr( $seg, $eq + 1 );
		}

		$freq = strtoupper( $parts['FREQ'] ?? '' );
		if ( ! in_array( $freq, array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ), true ) ) {
			return null; // SECONDLY/MINUTELY/HOURLY or missing FREQ -> unsupported
		}

		// Features we don't implement: bail so the caller keeps the single instance
		// rather than rendering a wrong recurrence.
		foreach ( array( 'BYMONTHDAY', 'BYSETPOS', 'BYMONTH', 'BYWEEKNO', 'BYYEARDAY', 'BYHOUR', 'BYMINUTE', 'BYSECOND' ) as $unsupported ) {
			if ( isset( $parts[ $unsupported ] ) ) {
				return null;
			}
		}

		$byday = array();
		if ( isset( $parts['BYDAY'] ) && '' !== $parts['BYDAY'] ) {
			foreach ( explode( ',', $parts['BYDAY'] ) as $d ) {
				$d = strtoupper( trim( $d ) );
				if ( ! preg_match( '/^(MO|TU|WE|TH|FR|SA|SU)$/', $d ) ) {
					return null; // ordinal BYDAY (2MO, -1FR) unsupported
				}
				$byday[] = $d;
			}
			// We only implement BYDAY for weekly recurrence.
			if ( 'WEEKLY' !== $freq ) {
				return null;
			}
		}

		$weekdays = array( 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7 );
		$wkst = strtoupper( $parts['WKST'] ?? 'MO' );
		if ( ! isset( $weekdays[ $wkst ] ) ) {
			return null;
		}

		return array(
			'freq'     => $freq,
			'interval' => isset( $parts['INTERVAL'] ) ? max( 1, (int) $parts['INTERVAL'] ) : 1,
			'count'    => isset( $parts['COUNT'] ) ? max( 0, (int) $parts['COUNT'] ) : null,
			'until'    => isset( $parts['UNTIL'] ) ? $this->parse_until( (string) $parts['UNTIL'], $local_tz ) : null,
			'byday'    => $byday,
			'wkst'     => $weekdays[ $wkst ],
		);
	}

	/**
	 * Parse UNTIL, retaining the DTSTART zone for floating local date-times.
	 * DATE and Z values remain UTC; comparisons elsewhere use absolute instants.
	 */
	private function parse_until( string $value, ?\DateTimeZone $local_tz = null ): ?\DateTimeImmutable {
		$value = trim( $value );
		if ( preg_match( '/^\d{8}$/', $value ) ) {
			// All-day UNTIL is inclusive of that whole day.
			$dt = \DateTimeImmutable::createFromFormat( '!Ymd', $value, new \DateTimeZone( 'UTC' ) );
			return false === $dt ? null : $dt->modify( '+1 day -1 second' );
		}
		if ( 'Z' === substr( $value, -1 ) ) {
			$dt = \DateTimeImmutable::createFromFormat( 'Ymd\THis\Z', $value, new \DateTimeZone( 'UTC' ) );
			return false === $dt ? null : $dt;
		}
		$dt = \DateTimeImmutable::createFromFormat( 'Ymd\THis', $value, $local_tz ?? $this->resolve_timezone( '' ) );
		return false === $dt ? null : $dt;
	}

	/**
	 * Generate occurrence start datetimes in chronological order, bounded by the
	 * rule's COUNT/UNTIL and the forward horizon (plus a hard safety cap). EXDATE
	 * filtering happens in the caller; per RFC 5545 excluded occurrences still
	 * count toward COUNT, so they ARE generated here.
	 *
	 * @param array{freq:string,interval:int,count:?int,until:?\DateTimeImmutable,byday:string[],wkst:int} $rule
	 * @return \DateTimeImmutable[]
	 */
	private function generate_starts( \DateTimeImmutable $dtstart, array $rule, \DateTimeImmutable $floor, \DateTimeImmutable $horizon ): array {
		$freq     = $rule['freq'];
		$interval = $rule['interval'];
		$count    = $rule['count'];
		$until    = $rule['until'];
		$byday    = $rule['byday'];

		$starts = array();
		if ( 0 === $count || $horizon < $dtstart || ( null !== $until && $until < $floor ) ) {
			return $starts;
		}

		$within = static function ( \DateTimeImmutable $occ ) use ( $until, $horizon ): bool {
			if ( null !== $until && $occ > $until ) {
				return false;
			}
			return $occ <= $horizon;
		};
		$local_floor   = $floor->setTimezone( $dtstart->getTimezone() );
		$local_horizon = $horizon->setTimezone( $dtstart->getTimezone() );

		if ( 'WEEKLY' === $freq && array() !== $byday ) {
			$map     = array( 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7 );
			$wkst = $rule['wkst'];
			$anchor_offset = ( (int) $dtstart->format( 'N' ) - $wkst + 7 ) % 7;
			$targets = array();
			foreach ( $byday as $d ) {
				$targets[] = ( $map[ $d ] - $wkst + 7 ) % 7;
			}
			$targets = array_values( array_unique( $targets ) );
			sort( $targets );

			$wall_clock = $dtstart->format( 'H:i:s' );

			// Week boundaries are civil dates, even if DTSTART's zone skipped
			// the whole WKST date (Apia 2011-12-30). Do date arithmetic in UTC,
			// then resolve only each target's wall clock in the DTSTART zone.
			$calendar_zone = new \DateTimeZone( 'UTC' );
			$anchor = ( new \DateTimeImmutable( $dtstart->format( 'Y-m-d' ) . ' 12:00:00', $calendar_zone ) )->modify( '-' . $anchor_offset . ' days' );
			$floor_date = new \DateTimeImmutable( $local_floor->format( 'Y-m-d' ), $calendar_zone );
			$end_date = new \DateTimeImmutable( $local_horizon->format( 'Y-m-d' ), $calendar_zone );
			$days_to_floor = max( 0, $this->calendar_days_between( $anchor, $floor_date ) );
			$days_to_end   = max( 0, $this->calendar_days_between( $anchor, $end_date ) );
			$week = max( 0, intdiv( intdiv( $days_to_floor, 7 ), $interval ) - 1 );
			$last_week = intdiv( intdiv( $days_to_end, 7 ), $interval );
			// Count skipped candidates arithmetically, including the partial first
			// week. COUNT is a limit on the series, not on visible/excluded results.
			$first_week_count = count( array_filter( $targets, static fn( int $day ): bool => $day >= $anchor_offset ) );
			$emitted = $week > 0 ? $first_week_count + ( $week - 1 ) * count( $targets ) : 0;
			$seen = array();
			if ( $week > 0 && null !== $count ) {
				// Arithmetic counts civil targets. Rare whole-day zone jumps can
				// normalize two targets to one instant, including before the floor.
				[ $duplicates, $seen ] = $this->weekly_history_duplicates( $dtstart, $anchor, $targets, $interval, $week );
				$emitted -= $duplicates;
			}
			$safety = 0;
			while ( $week <= $last_week && $safety++ < self::MAX_ITERATIONS ) {
				if ( null !== $count && $emitted >= $count ) {
					break;
				}
				// WKST of the DTSTART week, advanced by whole INTERVAL weeks.
				$week_start = $anchor->modify( '+' . ( $week * $interval ) . ' weeks' );
				++$week;

				foreach ( $targets as $n ) {
					$target_date = $week_start->modify( '+' . $n . ' days' )->format( 'Y-m-d' );
					$target = $target_date . ' ' . $wall_clock;
					$occ = $this->weekly_wall_start( $target, $dtstart->getTimezone() );
					if ( $occ < $dtstart ) {
						continue; // weekdays before the series start (first week only)
					}
					if ( ! $within( $occ ) ) {
						continue;
					}
					$key = $occ->getTimestamp();
					if ( isset( $seen[ $key ] ) ) {
						continue; // duplicate resolved instants do not consume COUNT
					}
					$seen[ $key ] = true;
					++$emitted;
					if ( $occ >= $floor ) {
						$starts[] = $occ;
					}
					if ( null !== $count && $emitted >= $count ) {
						return $starts;
					}
				}
			}
			return $starts;
		}

		// Non-BYDAY: step DTSTART by INTERVAL units. Compute each occurrence from
		// DTSTART + n*interval (not cumulatively) so MONTHLY/YEARLY don't drift
		// after a short-month skip.
		$unit       = array(
			'DAILY'   => 'days',
			'WEEKLY'  => 'weeks',
			'MONTHLY' => 'months',
			'YEARLY'  => 'years',
		)[ $freq ];
		$anchor_day = (int) $dtstart->format( 'd' );

		$periods_to_floor = $this->periods_between( $dtstart, $local_floor, $freq );
		$periods_to_end   = $this->periods_between( $dtstart, $local_horizon, $freq );
		$n = max( 0, intdiv( max( 0, $periods_to_floor ), $interval ) - 1 );
		$last_n = intdiv( max( 0, $periods_to_end ), $interval );
		$emitted = $this->count_prior_occurrences( $dtstart, $freq, $interval, $n );
		$safety = 0;
		while ( $n <= $last_n && $safety++ < self::MAX_ITERATIONS ) {
			if ( null !== $count && $emitted >= $count ) {
				break;
			}
			$occ = $dtstart->modify( '+' . ( $n * $interval ) . ' ' . $unit );
			++$n;
			if ( ! $within( $occ ) ) {
				break;
			}
			// MONTHLY/YEARLY: PHP rolls "Jan 31 + 1 month" over to Mar 3. Per RFC
			// 5545 a period without the anchor day-of-month is simply skipped.
			if ( ( 'MONTHLY' === $freq || 'YEARLY' === $freq ) && (int) $occ->format( 'd' ) !== $anchor_day ) {
				continue;
			}
			++$emitted;
			if ( $occ >= $floor ) {
				$starts[] = $occ;
			}
		}
		return $starts;
	}

	/** Resolve one weekly target, preserving gap normalization and the first fold. */
	private function weekly_wall_start( string $target, \DateTimeZone $zone ): \DateTimeImmutable {
		$occ = new \DateTimeImmutable( $target, $zone );
		$timestamp = $occ->getTimestamp();
		$offset = $occ->getOffset();
		foreach ( $zone->getTransitions( $timestamp - 172800, $timestamp ) ?: array() as $transition ) {
			$delta = $transition['offset'] - $offset;
			if ( $delta > 0 ) {
				$earlier = $occ->setTimestamp( $timestamp - $delta );
				if ( $earlier < $occ && $earlier->format( 'Y-m-d H:i:s' ) === $target ) {
					$occ = $earlier;
				}
			}
		}
		return $occ;
	}

	/** Correct fast-forwarded COUNT without walking historical recurrence weeks.
	 * Fixed wall clocks on distinct dates can collide only across whole-day
	 * forward jumps. Inspect those transition neighborhoods, not all candidates.
	 * @return array{int,array<int,true>} duplicate prefix count and seen instants
	 */
	private function weekly_history_duplicates( \DateTimeImmutable $dtstart, \DateTimeImmutable $anchor, array $targets, int $interval, int $week ): array {
		$zone = $dtstart->getTimezone();
		$clock = $dtstart->format( 'H:i:s' );
		$prefix_end = $week * $interval;
		$end = $anchor->modify( '+' . $prefix_end . ' weeks' )->getTimestamp() + 172800;
		$transitions = $zone->getTransitions( $dtstart->getTimestamp() - 172800, $end ) ?: array();
		$candidates = array();
		$member = function ( \DateTimeImmutable $date ) use ( $dtstart, $anchor, $targets, $interval ): ?int {
			if ( $date->format( 'Y-m-d' ) < $dtstart->format( 'Y-m-d' ) ) {
				return null;
			}
			$days = $this->calendar_days_between( $anchor, $date );
			$w = intdiv( $days, 7 );
			return $days >= 0 && $w % $interval === 0 && in_array( $days % 7, $targets, true ) ? $w : null;
		};
		for ( $i = 1; $i < count( $transitions ); ++$i ) {
			$jump = $transitions[ $i ]['offset'] - $transitions[ $i - 1 ]['offset'];
			if ( $jump < 86400 || $jump % 86400 !== 0 ) {
				continue;
			}
			$gap_start = $transitions[ $i ]['ts'] + $transitions[ $i - 1 ]['offset'];
			$gap_end = $transitions[ $i ]['ts'] + $transitions[ $i ]['offset'];
			$date = ( new \DateTimeImmutable( '@' . $gap_start ) )->setTime( 0, 0 );
			for ( ; $date->getTimestamp() < $gap_end; $date = $date->modify( '+1 day' ) ) {
				$wall = new \DateTimeImmutable( $date->format( 'Y-m-d' ) . ' ' . $clock, new \DateTimeZone( 'UTC' ) );
				if ( $wall->getTimestamp() < $gap_start || $wall->getTimestamp() >= $gap_end || null === $member( $date ) ) {
					continue;
				}
				$occ = $this->weekly_wall_start( $wall->format( 'Y-m-d H:i:s' ), $zone );
				$other = new \DateTimeImmutable( $occ->format( 'Y-m-d' ), new \DateTimeZone( 'UTC' ) );
				if ( null === $member( $other ) || $this->weekly_wall_start( $other->format( 'Y-m-d' ) . ' ' . $clock, $zone )->getTimestamp() !== $occ->getTimestamp() ) {
					continue;
				}
				foreach ( array( $date, $other ) as $candidate ) {
					if ( $member( $candidate ) < $prefix_end ) {
						$candidates[ $occ->getTimestamp() ][ $candidate->format( 'Y-m-d' ) ] = true;
					}
				}
			}
		}
		$duplicates = 0;
		$seen = array();
		foreach ( $candidates as $key => $dates ) {
			$duplicates += count( $dates ) - 1;
			$seen[ $key ] = true;
		}
		return array( $duplicates, $seen );
	}

	/** Civil days, rather than 86400-second periods, preserve local time over DST. */
	private function calendar_days_between( \DateTimeImmutable $start, \DateTimeImmutable $end ): int {
		return (int) $start->setTime( 0, 0 )->diff( $end->setTime( 0, 0 ) )->format( '%r%a' );
	}

	private function periods_between( \DateTimeImmutable $start, \DateTimeImmutable $end, string $freq ): int {
		if ( 'DAILY' === $freq || 'WEEKLY' === $freq ) {
			$days = $this->calendar_days_between( $start, $end );
			return 'WEEKLY' === $freq ? intdiv( $days, 7 ) : $days;
		}
		$years = (int) $end->format( 'Y' ) - (int) $start->format( 'Y' );
		return 'YEARLY' === $freq ? $years : $years * 12 + (int) $end->format( 'n' ) - (int) $start->format( 'n' );
	}

	/**
	 * Count skipped valid instances without walking a decades-old series. Monthly
	 * and yearly short-date skips repeat over the Gregorian 400-year cycle, so
	 * at most 4800 cheap checkdate calls are needed, independent of series age.
	 */
	private function count_prior_occurrences( \DateTimeImmutable $start, string $freq, int $interval, int $periods ): int {
		$day = (int) $start->format( 'j' );
		if ( $periods === 0 || 'DAILY' === $freq || 'WEEKLY' === $freq || $day <= 28 ) {
			return $periods;
		}
		$cycle = 'MONTHLY' === $freq ? 4800 : 400;
		$a = $cycle;
		$b = $interval % $cycle;
		while ( $b > 0 ) {
			[ $a, $b ] = array( $b, $a % $b );
		}
		$cycle = intdiv( $cycle, $a );
		$valid = 0;
		$remainder_valid = 0;
		$limit = min( $periods, $cycle );
		for ( $n = 0; $n < $limit; ++$n ) {
			if ( 'MONTHLY' === $freq ) {
				$month_index = ( (int) $start->format( 'Y' ) % 400 ) * 12 + (int) $start->format( 'n' ) - 1 + $n * ( $interval % 4800 );
				$month = $month_index % 12 + 1;
				$year = intdiv( $month_index, 12 ) % 400 + 2000;
			} else {
				$month = (int) $start->format( 'n' );
				$year = ( (int) $start->format( 'Y' ) + $n * ( $interval % 400 ) ) % 400 + 2000;
			}
			if ( checkdate( $month, $day, $year ) ) {
				++$valid;
				if ( $n < $periods % $cycle ) {
					++$remainder_valid;
				}
			}
		}
		return $periods < $cycle ? $valid : intdiv( $periods, $cycle ) * $valid + $remainder_valid;
	}

	/**
	 * Collect typed EXDATE keys: floating DATE or exact DATE-TIME instant.
	 *
	 * @param array<string, mixed> $props
	 * @return array<string,true>
	 */
	private function collect_exdate_keys( array $props, bool $all_day, \DateTimeZone $tz ): array {
		if ( empty( $props['__EXDATE'] ) || ! is_array( $props['__EXDATE'] ) ) {
			return array();
		}
		$keys = array();
		foreach ( $props['__EXDATE'] as $prop ) {
			$ex_tzid = $prop['params']['TZID'] ?? '';
			$ex_tz   = '' !== $ex_tzid ? ( $this->try_make_tz( $ex_tzid ) ?? $tz ) : $tz;
			foreach ( explode( ',', $prop['value'] ) as $value ) {
				$value = trim( $value );
				if ( '' === $value ) {
					continue;
				}
				$is_date = 1 === preg_match( '/^\d{8}$/D', $value );
				$value_type = strtoupper( $prop['params']['VALUE'] ?? ( $is_date ? 'DATE' : 'DATE-TIME' ) );
				if ( $is_date !== $all_day || $value_type !== ( $is_date ? 'DATE' : 'DATE-TIME' ) ) {
					continue;
				}
				if ( $is_date ) {
					$dt = \DateTimeImmutable::createFromFormat( '!Ymd', $value, new \DateTimeZone( 'UTC' ) );
				} elseif ( 'Z' === substr( $value, -1 ) ) {
					$dt = \DateTimeImmutable::createFromFormat( 'Ymd\THis\Z', $value, new \DateTimeZone( 'UTC' ) );
				} else {
					$dt = \DateTimeImmutable::createFromFormat( 'Ymd\THis', $value, $ex_tz );
				}
				if ( false === $dt ) {
					continue;
				}
				$keys[ $this->occurrence_key( $dt, $all_day ) ] = true;
			}
		}
		return $keys;
	}

	private function try_make_tz( string $name ): ?\DateTimeZone {
		try {
			return new \DateTimeZone( $name );
		} catch ( \Exception $e ) {
			return null;
		}
	}
}
