<?php
/**
 * iCalendar (RFC 5545) lezen tot bezette blokken. Zonder WordPress, dus apart te testen.
 *
 * Ondersteunt: gevouwen regels, DTSTART/DTEND/DURATION, UTC, TZID (IANA en de gangbare Windows-namen van Outlook),
 * zwevende tijden, hele dagen, RRULE (DAILY/WEEKLY/MONTHLY/YEARLY met INTERVAL, COUNT, UNTIL, BYDAY, BYMONTHDAY),
 * EXDATE, RECURRENCE-ID (gewijzigde exemplaren), TRANSP:TRANSPARENT en STATUS:CANCELLED (tellen niet als bezet).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Engine;

defined( 'ZEPLANIX_FLOW_TESTING' ) || defined( 'ABSPATH' ) || exit;

/**
 * iCal-lezer.
 */
final class Ical {

	/** Veiligheidsgrens voor herhalingen per afspraak. */
	const MAX_ITER = 5000;

	/** Windows-tijdzones (Outlook/Exchange) → IANA. */
	const WINDOWS = array(
		'Romance Standard Time'          => 'Europe/Brussels',
		'W. Europe Standard Time'        => 'Europe/Amsterdam',
		'Central Europe Standard Time'   => 'Europe/Budapest',
		'Central European Standard Time' => 'Europe/Warsaw',
		'GMT Standard Time'              => 'Europe/London',
		'Greenwich Standard Time'        => 'Atlantic/Reykjavik',
		'E. Europe Standard Time'        => 'Europe/Chisinau',
		'FLE Standard Time'              => 'Europe/Helsinki',
		'GTB Standard Time'              => 'Europe/Bucharest',
		'Eastern Standard Time'          => 'America/New_York',
		'Central Standard Time'          => 'America/Chicago',
		'Mountain Standard Time'         => 'America/Denver',
		'Pacific Standard Time'          => 'America/Los_Angeles',
		'UTC'                            => 'UTC',
	);

	/** @var \DateTimeZone */
	private $tz;

	/**
	 * @param \DateTimeZone $tz Tijdzone van de site (voor zwevende tijden en hele dagen).
	 */
	public function __construct( \DateTimeZone $tz ) {
		$this->tz = $tz;
	}

	/**
	 * Bezette blokken binnen een venster.
	 *
	 * @param string $ics  Inhoud.
	 * @param int    $from Begin venster (Unix).
	 * @param int    $to   Einde venster (Unix).
	 * @return array<int,array{0:int,1:int}> Gesorteerd, samengevoegd.
	 * @throws \InvalidArgumentException Geen geldige agenda.
	 */
	public function busy( $ics, $from, $to ) {
		$ics = (string) $ics;
		if ( false === stripos( $ics, 'BEGIN:VCALENDAR' ) ) {
			throw new \InvalidArgumentException( 'not-ical' );
		}
		$events    = $this->events( $ics );
		$overrides = array();
		foreach ( $events as $e ) {
			if ( isset( $e['RECURRENCE-ID'] ) ) {
				$rid = $this->dt( $e['RECURRENCE-ID'] );
				if ( $rid ) {
					$overrides[ ( $e['UID']['v'] ?? '' ) . '|' . $rid[0]->getTimestamp() ] = true;
				}
			}
		}
		$out = array();
		foreach ( $events as $e ) {
			if ( ! isset( $e['DTSTART'] ) ) {
				continue;
			}
			$transp = strtoupper( $e['TRANSP']['v'] ?? '' );
			$status = strtoupper( $e['STATUS']['v'] ?? '' );
			if ( 'TRANSPARENT' === $transp || 'CANCELLED' === $status ) {
				continue;
			}
			$start = $this->dt( $e['DTSTART'] );
			if ( ! $start ) {
				continue;
			}
			list( $s, $allday ) = $start;
			$len = $this->length( $e, $s, $allday );
			if ( $len <= 0 ) {
				continue;
			}
			$uid = $e['UID']['v'] ?? '';
			if ( isset( $e['RRULE'] ) && ! isset( $e['RECURRENCE-ID'] ) ) {
				$ex = $this->exdates( $e );
				foreach ( $this->expand( $s, $this->rrule( $e['RRULE']['v'] ), $to, $from ) as $occ ) {
					$t = $occ->getTimestamp();
					if ( isset( $ex[ $t ] ) || isset( $overrides[ $uid . '|' . $t ] ) ) {
						continue;
					}
					$this->add( $out, $occ, $len, $allday, $from, $to );
				}
			} else {
				$this->add( $out, $s, $len, $allday, $from, $to );
			}
		}
		return $this->merge( $out );
	}

	/** Exemplaar toevoegen als het het venster raakt. Hele dagen: lengte in dagen (zomertijd-veilig). */
	private function add( array &$out, \DateTimeImmutable $s, $len, $allday, $from, $to ) {
		$e  = $allday ? $s->modify( '+' . (int) $len . ' days' ) : $s->modify( '+' . (int) $len . ' seconds' );
		$st = $s->getTimestamp();
		$et = $e->getTimestamp();
		if ( $et > $from && $st < $to ) {
			$out[] = array( max( $st, $from ), min( $et, $to ) );
		}
	}

	/** Duur: seconden, of dagen bij een hele dag. */
	private function length( array $e, \DateTimeImmutable $s, $allday ) {
		if ( isset( $e['DTEND'] ) ) {
			$end = $this->dt( $e['DTEND'] );
			if ( ! $end ) {
				return 0;
			}
			if ( $allday ) {
				return (int) round( ( $end[0]->getTimestamp() - $s->getTimestamp() ) / 86400 );
			}
			return $end[0]->getTimestamp() - $s->getTimestamp();
		}
		if ( isset( $e['DURATION'] ) ) {
			try {
				$iv  = new \DateInterval( ltrim( strtoupper( $e['DURATION']['v'] ), '+' ) );
				$sec = $s->add( $iv )->getTimestamp() - $s->getTimestamp();
				return $allday ? (int) max( 1, round( $sec / 86400 ) ) : $sec;
			} catch ( \Exception $ex ) {
				return 0;
			}
		}
		return $allday ? 1 : 0; // RFC: hele dag zonder einde = 1 dag; tijdstip zonder einde = geen duur.
	}

	/** EXDATE-tijdstippen. */
	private function exdates( array $e ) {
		$out = array();
		foreach ( $e['_EXDATE'] ?? array() as $p ) {
			foreach ( explode( ',', $p['v'] ) as $v ) {
				$d = $this->dt( array( 'v' => trim( $v ), 'p' => $p['p'] ) );
				if ( $d ) {
					$out[ $d[0]->getTimestamp() ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * VEVENT-blokken als [ NAAM => [ 'v' => waarde, 'p' => params ] ]. EXDATE kan meerdere keren voorkomen.
	 */
	private function events( $ics ) {
		$ics    = preg_replace( "/\r?\n[ \t]/", '', str_replace( "\r\n", "\n", $ics ) );
		$events = array();
		$cur    = null;
		$depth  = 0;
		foreach ( explode( "\n", $ics ) as $line ) {
			$line = rtrim( $line, "\r" );
			if ( '' === $line ) {
				continue;
			}
			$u = strtoupper( $line );
			if ( 'BEGIN:VEVENT' === $u ) {
				$cur   = array();
				$depth = 0;
				continue;
			}
			if ( null === $cur ) {
				continue;
			}
			if ( 'END:VEVENT' === $u ) {
				$events[] = $cur;
				$cur      = null;
				continue;
			}
			if ( 0 === strpos( $u, 'BEGIN:' ) ) {
				$depth++; // VALARM e.d. overslaan.
				continue;
			}
			if ( 0 === strpos( $u, 'END:' ) ) {
				$depth = max( 0, $depth - 1 );
				continue;
			}
			if ( $depth > 0 ) {
				continue;
			}
			$pos = strpos( $line, ':' );
			if ( false === $pos ) {
				continue;
			}
			$head   = explode( ';', substr( $line, 0, $pos ) );
			$name   = strtoupper( array_shift( $head ) );
			$params = array();
			foreach ( $head as $h ) {
				$kv = explode( '=', $h, 2 );
				if ( 2 === count( $kv ) ) {
					$params[ strtoupper( $kv[0] ) ] = trim( $kv[1], '"' );
				}
			}
			$prop = array( 'v' => substr( $line, $pos + 1 ), 'p' => $params );
			if ( 'EXDATE' === $name ) {
				$cur['_EXDATE'][] = $prop;
			} else {
				$cur[ $name ] = $prop;
			}
		}
		return $events;
	}

	/**
	 * Datum/tijd lezen.
	 *
	 * @return array{0:\DateTimeImmutable,1:bool}|null [ tijdstip, hele dag ].
	 */
	private function dt( array $prop ) {
		$v = trim( $prop['v'] );
		$p = $prop['p'] ?? array();
		if ( 'DATE' === strtoupper( $p['VALUE'] ?? '' ) || preg_match( '/^\d{8}$/', $v ) ) {
			$d = \DateTimeImmutable::createFromFormat( '!Ymd', substr( $v, 0, 8 ), $this->zone( $p ) );
			return $d ? array( $d, true ) : null;
		}
		if ( ! preg_match( '/^(\d{8})T(\d{6})(Z?)$/', $v, $m ) ) {
			return null;
		}
		$tz = 'Z' === $m[3] ? new \DateTimeZone( 'UTC' ) : $this->zone( $p );
		$d  = \DateTimeImmutable::createFromFormat( 'Ymd His', $m[1] . ' ' . $m[2], $tz );
		return $d ? array( $d, false ) : null;
	}

	/** Tijdzone uit TZID, anders die van de site. */
	private function zone( array $p ) {
		$id = trim( (string) ( $p['TZID'] ?? '' ) );
		if ( '' === $id ) {
			return $this->tz;
		}
		$id = self::WINDOWS[ $id ] ?? preg_replace( '#^/?(mozilla\.org/[^/]+/)?#', '', $id );
		try {
			return new \DateTimeZone( $id );
		} catch ( \Exception $e ) {
			return $this->tz;
		}
	}

	/** RRULE → array. */
	private function rrule( $v ) {
		$r = array();
		foreach ( explode( ';', strtoupper( (string) $v ) ) as $part ) {
			$kv = explode( '=', $part, 2 );
			if ( 2 === count( $kv ) ) {
				$r[ $kv[0] ] = $kv[1];
			}
		}
		return $r;
	}

	/**
	 * Herhalingen tot $to (lokale tijd van DTSTART, dus zomertijd blijft op hetzelfde uur).
	 *
	 * @return \DateTimeImmutable[]
	 */
	private function expand( \DateTimeImmutable $s, array $r, $to, $from = 0 ) {
		$freq  = $r['FREQ'] ?? '';
		$int   = max( 1, (int) ( $r['INTERVAL'] ?? 1 ) );
		$count = isset( $r['COUNT'] ) ? max( 0, (int) $r['COUNT'] ) : null;
		$until = null;
		if ( isset( $r['UNTIL'] ) ) {
			$u     = $this->dt( array( 'v' => $r['UNTIL'], 'p' => array() ) );
			$until = $u ? ( $u[1] ? $u[0]->setTimezone( $s->getTimezone() )->setTime( 23, 59, 59 ) : $u[0] )->getTimestamp() : null;
		}
		$days  = array( 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7 );
		$byday = array();
		foreach ( array_filter( explode( ',', $r['BYDAY'] ?? '' ) ) as $bd ) {
			if ( preg_match( '/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', $bd, $m ) ) {
				$byday[] = array( '' === $m[1] ? 0 : (int) $m[1], $days[ $m[2] ] );
			}
		}
		$bymd = array_map( 'intval', array_filter( explode( ',', $r['BYMONTHDAY'] ?? '' ) ) );
		$out  = array();
		$n    = 0;
		$h    = (int) $s->format( 'G' );
		$i    = (int) $s->format( 'i' );
		$sec  = (int) $s->format( 's' );
		$st   = $s->getTimestamp();
		$emit = function ( \DateTimeImmutable $d ) use ( &$out, &$n, $count, $until, $to, $st ) {
			$t = $d->getTimestamp();
			if ( $t < $st ) {
				return true;
			}
			if ( ( null !== $count && $n >= $count ) || ( null !== $until && $t > $until ) || $t > $to ) {
				return false;
			}
			$n++;
			$out[] = $d;
			return true;
		};
		// Zonder COUNT: meteen naar het venster springen (een reeks van jaren geleden mag de grens niet opgebruiken).
		$k0 = 0;
		if ( null === $count && $from > $st ) {
			$gap  = $from - $st;
			$unit = array( 'DAILY' => 86400, 'WEEKLY' => 604800, 'MONTHLY' => 2419200, 'YEARLY' => 31536000 );
			if ( isset( $unit[ $freq ] ) ) {
				$k0 = max( 0, (int) floor( $gap / ( $unit[ $freq ] * $int ) ) - 2 );
				if ( 'MONTHLY' === $freq ) {
					$k0 = max( 0, (int) floor( ( ( (int) gmdate( 'Y', $from ) - (int) $s->format( 'Y' ) ) * 12 + (int) gmdate( 'n', $from ) - (int) $s->format( 'n' ) ) / $int ) - 2 );
				}
			}
		}
		for ( $k = $k0; $k < $k0 + self::MAX_ITER; $k++ ) {
			$cands = array();
			if ( 'DAILY' === $freq ) {
				$cands[] = $s->modify( '+' . ( $k * $int ) . ' days' );
			} elseif ( 'WEEKLY' === $freq ) {
				$monday = $s->modify( '-' . ( (int) $s->format( 'N' ) - 1 ) . ' days' )->modify( '+' . ( $k * $int ) . ' weeks' );
				$list   = $byday ? array_unique( array_map( static function ( $x ) { return $x[1]; }, $byday ) ) : array( (int) $s->format( 'N' ) );
				sort( $list );
				foreach ( $list as $wd ) {
					$cands[] = $monday->modify( '+' . ( $wd - 1 ) . ' days' )->setTime( $h, $i, $sec );
				}
			} elseif ( 'MONTHLY' === $freq ) {
				$first = $s->modify( 'first day of this month' )->modify( '+' . ( $k * $int ) . ' months' )->setTime( $h, $i, $sec );
				if ( $byday ) {
					foreach ( $byday as $bd ) {
						$c = $this->nth_weekday( $first, $bd[0] ? $bd[0] : 1, $bd[1] );
						if ( $c ) {
							$cands[] = $c;
						}
					}
				} else {
					foreach ( $bymd ? $bymd : array( (int) $s->format( 'j' ) ) as $md ) {
						$dim = (int) $first->format( 't' );
						$day = $md < 0 ? $dim + $md + 1 : $md;
						if ( $day >= 1 && $day <= $dim ) {
							$cands[] = $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $day );
						}
					}
				}
				usort( $cands, static function ( $a, $b ) { return $a <=> $b; } );
			} elseif ( 'YEARLY' === $freq ) {
				$y = (int) $s->format( 'Y' ) + $k * $int;
				if ( checkdate( (int) $s->format( 'n' ), (int) $s->format( 'j' ), $y ) ) {
					$cands[] = $s->setDate( $y, (int) $s->format( 'n' ), (int) $s->format( 'j' ) );
				}
			} else {
				return array( $s ); // Onbekende regel: alleen het eerste exemplaar.
			}
			foreach ( $cands as $c ) {
				if ( ! $emit( $c ) ) {
					return $out;
				}
			}
		}
		return $out;
	}

	/** De n-de (of -1 = laatste) weekdag van een maand. */
	private function nth_weekday( \DateTimeImmutable $first, $nth, $wd ) {
		$dim = (int) $first->format( 't' );
		if ( $nth > 0 ) {
			$off = ( $wd - (int) $first->format( 'N' ) + 7 ) % 7;
			$day = 1 + $off + 7 * ( $nth - 1 );
		} else {
			$last = $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $dim );
			$off  = ( (int) $last->format( 'N' ) - $wd + 7 ) % 7;
			$day  = $dim - $off - 7 * ( -$nth - 1 );
		}
		return ( $day >= 1 && $day <= $dim ) ? $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $day ) : null;
	}

	/** Overlappende blokken samenvoegen. */
	private function merge( array $list ) {
		usort( $list, static function ( $a, $b ) { return $a[0] <=> $b[0]; } );
		$out = array();
		foreach ( $list as $b ) {
			$last = count( $out ) - 1;
			if ( $last >= 0 && $b[0] <= $out[ $last ][1] ) {
				$out[ $last ][1] = max( $out[ $last ][1], $b[1] );
			} else {
				$out[] = $b;
			}
		}
		return $out;
	}
}
