<?php
/**
 * Beschikbaarheidsmotor van Zeplanix Flow.
 *
 * Pure PHP zonder WordPress-afhankelijkheden, zodat de motor los te testen is.
 * Alle tijdstippen die erin of eruit gaan zijn DateTimeImmutable; intern rekent de motor met Unix-tijd (UTC),
 * werktijden worden in de tijdzone van de site geïnterpreteerd. Zo blijft zomer-/wintertijd correct.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Engine;

defined( 'ZEPLANIX_FLOW_TESTING' ) || defined( 'ABSPATH' ) || exit;

/**
 * Berekent vrije tijdsloten.
 */
final class Availability {

	/** @var \DateTimeZone */
	private $tz;

	/**
	 * @param \DateTimeZone $tz Tijdzone van de zaak (site).
	 */
	public function __construct( \DateTimeZone $tz ) {
		$this->tz = $tz;
	}

	/**
	 * Vrije tijdsloten berekenen.
	 *
	 * @param array $service {
	 *     @type int      $duration      Duur in minuten (bij meerdere diensten: de som).
	 *     @type int      $buffer_before Voorbereidingstijd in minuten (standaard 0).
	 *     @type int      $buffer_after  Opruimtijd in minuten (standaard 0).
	 *     @type int      $step          Stap tussen begintijden in minuten (standaard = duur, max 60).
	 *     @type int[]    $resource_ids  Benodigde middelen (stoel, brug, kamer); elk moet tegelijk vrij zijn (C6).
	 *     @type int|null $resource_id   Oude vorm: één middel of null (gebruikt als resource_ids ontbreekt).
	 * }
	 * @param array $staff Lijst medewerkers: [ 'id' => int, 'weekly' => [ isoDag => [ ['09:00','12:00'], … ] ],
	 *                     'exceptions' => [ 'Y-m-d' => [ ['10:00','14:00'] ] ] (lege lijst = gesloten),
	 *                     'busy' => [ [ DateTimeImmutable start, DateTimeImmutable end ], … ] (bezette blokken incl. buffers) ].
	 * @param array $resources [ id => [ 'capacity' => int, 'busy' => [ [start, end], … ] ] ].
	 * @param array $window {
	 *     @type string             $from         Eerste dag (Y-m-d, lokale tijd).
	 *     @type string             $to           Laatste dag (Y-m-d, lokale tijd).
	 *     @type \DateTimeImmutable $now          Huidig moment.
	 *     @type int                $lead_minutes Minimale tijd tussen nu en de afspraak.
	 *     @type int                $horizon_days Hoe ver vooruit geboekt mag worden.
	 * }
	 * @param bool  $any_staff true = één lijst met unieke begintijden (eerste vrije medewerker), false = per medewerker.
	 * @return array Lijst [ 'start' => DateTimeImmutable, 'end' => DateTimeImmutable, 'staff_id' => int ], gesorteerd.
	 */
	public function slots( array $service, array $staff, array $resources, array $window, $any_staff = true ) {
		$duration = max( 1, (int) $service['duration'] ) * 60;
		$before   = max( 0, (int) ( $service['buffer_before'] ?? 0 ) ) * 60;
		$after    = max( 0, (int) ( $service['buffer_after'] ?? 0 ) ) * 60;
		$step     = (int) ( $service['step'] ?? 0 );
		$step     = ( $step > 0 ? $step : min( 60, (int) $service['duration'] ) ) * 60;
		$res_ids  = self::resource_ids( $service );
		// Capaciteit (M3b): bij seats > 1 delen boekingen van dezelfde dienst de plaatsen ('shared' per medewerker).
		$seats    = max( 1, (int) ( $service['seats'] ?? 1 ) );
		$party    = max( 1, (int) ( $service['party'] ?? 1 ) );
		if ( $seats > 1 && $party > $seats ) {
			return array();
		}

		$now      = $window['now']->getTimestamp();
		$earliest = $now + max( 0, (int) ( $window['lead_minutes'] ?? 0 ) ) * 60;
		$today    = $window['now']->setTimezone( $this->tz )->setTime( 0, 0 );
		$last_day = $today->modify( '+' . max( 0, (int) ( $window['horizon_days'] ?? 365 ) ) . ' days' )->format( 'Y-m-d' );
		$to       = min( $window['to'], $last_day );

		// Middelen (C6): elk gevraagd middel moet bestaan; ontbreekt er één (inactief, verwijderd), dan geen momenten.
		$res_list = array();
		foreach ( $res_ids as $res_id ) {
			if ( ! isset( $resources[ $res_id ] ) ) {
				return array();
			}
			$res_list[] = array(
				max( 1, (int) $resources[ $res_id ]['capacity'] ),
				$this->to_intervals( $resources[ $res_id ]['busy'] ?? array() ),
			);
		}

		$out = array();
		foreach ( $staff as $member ) {
			$busy   = $this->to_intervals( $member['busy'] ?? array() );
			$shared = $seats > 1 ? $this->to_weighted( $member['shared'] ?? array() ) : array();
			$day  = new \DateTimeImmutable( $window['from'] . ' 00:00', $this->tz );
			while ( $day->format( 'Y-m-d' ) <= $to ) {
				foreach ( $this->ranges_for_day( $member, $day ) as $range ) {
					list( $r_start, $r_end ) = $range;
					for ( $t = $r_start; $t + $duration <= $r_end; $t += $step ) {
						if ( $t < $earliest ) {
							continue;
						}
						$occ_start = $t - $before;
						$occ_end   = $t + $duration + $after;
						if ( $this->overlaps_any( $occ_start, $occ_end, $busy ) ) {
							continue;
						}
						if ( ! $this->resources_free( $occ_start, $occ_end, $res_list ) ) {
							continue;
						}
						$left = 0;
						if ( $seats > 1 ) {
							$left = $seats - $this->max_concurrent( $occ_start, $occ_end, $shared );
							if ( $left < $party ) {
								continue;
							}
						}
						$out[] = array( $t, (int) $member['id'], $left );
					}
				}
				$day = $day->modify( '+1 day' );
			}
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
			}
		);
		if ( $any_staff ) {
			$seen = array();
			$out  = array_values(
				array_filter(
					$out,
					static function ( $s ) use ( &$seen ) {
						if ( isset( $seen[ $s[0] ] ) ) {
							return false;
						}
						$seen[ $s[0] ] = true;
						return true;
					}
				)
			);
		}

		$utc = new \DateTimeZone( 'UTC' );
		return array_map(
			function ( $s ) use ( $duration, $utc ) {
				return array(
					'start'    => ( new \DateTimeImmutable( '@' . $s[0] ) )->setTimezone( $this->tz ),
					'end'      => ( new \DateTimeImmutable( '@' . ( $s[0] + $duration ) ) )->setTimezone( $this->tz ),
					'staff_id' => $s[1],
					'left'     => $s[2],
				);
			},
			$out
		);
	}

	/**
	 * Controleert of één concreet tijdslot (nog) vrij is. Gebruikt vlak voor het opslaan, binnen de lock.
	 *
	 * @return bool
	 */
	public function is_free( array $service, array $member, array $resources, \DateTimeImmutable $start, \DateTimeImmutable $now, $lead_minutes = 0 ) {
		$local = $start->setTimezone( $this->tz );
		$found = $this->slots(
			$service,
			array( $member ),
			$resources,
			array(
				'from'         => $local->format( 'Y-m-d' ),
				'to'           => $local->format( 'Y-m-d' ),
				'now'          => $now,
				'lead_minutes' => $lead_minutes,
				'horizon_days' => 3650,
			),
			false
		);
		foreach ( $found as $slot ) {
			if ( $slot['start']->getTimestamp() === $start->getTimestamp() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Waarom is één concreet tijdslot niet vrij? Zelfde regels als slots(), maar per voorwaarde een reden.
	 * Een lege lijst betekent: vrij (dan geeft is_free() ook true).
	 *
	 * @param array              $service   Zie slots().
	 * @param array              $member    Eén medewerker (zie slots()).
	 * @param array              $resources Zie slots().
	 * @param \DateTimeImmutable $start     Gevraagd begin.
	 * @param array              $window    now, lead_minutes, horizon_days.
	 * @return array Lijst [ 'code' => past|lead|horizon|day_off|hours|grid|busy|resource_off|resource_full|seats, … ].
	 *               Bij busy: 'blocks' = indexen in $member['busy'] die overlappen.
	 */
	public function explain( array $service, array $member, array $resources, \DateTimeImmutable $start, array $window ) {
		$out      = array();
		$t        = $start->getTimestamp();
		$duration = max( 1, (int) $service['duration'] ) * 60;
		$before   = max( 0, (int) ( $service['buffer_before'] ?? 0 ) ) * 60;
		$after    = max( 0, (int) ( $service['buffer_after'] ?? 0 ) ) * 60;
		$step     = (int) ( $service['step'] ?? 0 );
		$step     = ( $step > 0 ? $step : min( 60, (int) $service['duration'] ) ) * 60;
		$now      = $window['now']->getTimestamp();
		$lead     = max( 0, (int) ( $window['lead_minutes'] ?? 0 ) );
		$local    = $start->setTimezone( $this->tz );

		// Vooruitboektijd en horizon.
		if ( $t < $now ) {
			$out[] = array( 'code' => 'past' );
		} elseif ( $t < $now + $lead * 60 ) {
			$out[] = array( 'code' => 'lead', 'minutes' => $lead );
		}
		$horizon  = max( 0, (int) ( $window['horizon_days'] ?? 365 ) );
		$last_day = $window['now']->setTimezone( $this->tz )->setTime( 0, 0 )->modify( '+' . $horizon . ' days' )->format( 'Y-m-d' );
		if ( $local->format( 'Y-m-d' ) > $last_day ) {
			$out[] = array( 'code' => 'horizon', 'days' => $horizon );
		}

		// Werkuren en startrooster.
		$day    = new \DateTimeImmutable( $local->format( 'Y-m-d' ) . ' 00:00', $this->tz );
		$ranges = $this->ranges_for_day( $member, $day );
		if ( ! $ranges ) {
			$out[] = array( 'code' => 'day_off', 'exception' => isset( $member['exceptions'] ) && array_key_exists( $day->format( 'Y-m-d' ), $member['exceptions'] ) );
		} else {
			$inside = false;
			$grid   = false;
			foreach ( $ranges as $r ) {
				if ( $t >= $r[0] && $t + $duration <= $r[1] ) {
					$inside = true;
					if ( 0 === ( $t - $r[0] ) % $step ) {
						$grid = true;
					}
				}
			}
			if ( ! $inside ) {
				$out[] = array( 'code' => 'hours', 'ranges' => $ranges );
			} elseif ( ! $grid ) {
				$out[] = array( 'code' => 'grid', 'step' => (int) ( $step / 60 ) );
			}
		}

		// Bezette blokken (afspraken, externe agenda, reistijd): indexen teruggeven zodat de oproeper ze kan benoemen.
		$occ_start = $t - $before;
		$occ_end   = $t + $duration + $after;
		$hits      = array();
		foreach ( array_values( $member['busy'] ?? array() ) as $i => $pair ) {
			$s = $pair[0] instanceof \DateTimeInterface ? $pair[0]->getTimestamp() : (int) $pair[0];
			$e = $pair[1] instanceof \DateTimeInterface ? $pair[1]->getTimestamp() : (int) $pair[1];
			if ( $e > $s && $s < $occ_end && $e > $occ_start ) {
				$hits[] = $i;
			}
		}
		if ( $hits ) {
			$out[] = array( 'code' => 'busy', 'blocks' => $hits );
		}

		// Middelen (C6): per middel een eigen reden, met het id zodat de oproeper het juiste middel kan noemen.
		foreach ( self::resource_ids( $service ) as $res_id ) {
			if ( ! isset( $resources[ $res_id ] ) ) {
				$out[] = array( 'code' => 'resource_off', 'resource_id' => $res_id );
			} else {
				$cap = max( 1, (int) $resources[ $res_id ]['capacity'] );
				if ( $this->max_concurrent( $occ_start, $occ_end, $this->to_intervals( $resources[ $res_id ]['busy'] ?? array() ) ) >= $cap ) {
					$out[] = array( 'code' => 'resource_full', 'resource_id' => $res_id, 'capacity' => $cap );
				}
			}
		}

		// Groepsplaatsen.
		$seats = max( 1, (int) ( $service['seats'] ?? 1 ) );
		$party = max( 1, (int) ( $service['party'] ?? 1 ) );
		if ( $seats > 1 ) {
			$left = $seats - $this->max_concurrent( $occ_start, $occ_end, $this->to_weighted( $member['shared'] ?? array() ) );
			if ( $left < $party ) {
				$out[] = array( 'code' => 'seats', 'left' => max( 0, $left ), 'party' => $party );
			}
		}
		return $out;
	}

	/**
	 * Gevraagde middelen van een dienst (C6): 'resource_ids' (lijst), anders de oude 'resource_id' (één of null).
	 * Positieve gehele getallen, uniek, gesorteerd.
	 *
	 * @param array $service Zie slots().
	 * @return int[]
	 */
	public static function resource_ids( array $service ) {
		if ( isset( $service['resource_ids'] ) && is_array( $service['resource_ids'] ) ) {
			$ids = $service['resource_ids'];
		} elseif ( isset( $service['resource_id'] ) && null !== $service['resource_id'] ) {
			$ids = array( $service['resource_id'] );
		} else {
			$ids = array();
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Zijn alle middelen op [s, e) onder hun capaciteit? (EN-regel, C6.)
	 *
	 * @param int   $s    Begin (Unix).
	 * @param int   $e    Einde (Unix).
	 * @param array $list [ [capaciteit, intervallen], … ].
	 * @return bool
	 */
	private function resources_free( $s, $e, array $list ) {
		foreach ( $list as $res ) {
			if ( $this->max_concurrent( $s, $e, $res[1] ) >= $res[0] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Werkblokken van een medewerker over een reeks lokale dagen (M9a, invulgraad), als Unix-tijden, gesorteerd.
	 * Zelfde regels als bij het boeken: weekrooster, of de uitzondering van die dag (lege lijst = gesloten).
	 *
	 * @param array  $member [ 'weekly' => …, 'exceptions' => … ] zoals bij slots().
	 * @param string $from   Eerste dag (Y-m-d, lokaal).
	 * @param string $to     Laatste dag (Y-m-d, lokaal), inbegrepen.
	 * @return array [ [int, int], … ]
	 */
	public function work_ranges( array $member, $from, $to ) {
		$day  = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $from, $this->tz );
		$last = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $to, $this->tz );
		$out  = array();
		if ( ! $day || ! $last ) {
			return $out;
		}
		for ( $i = 0; $day <= $last && $i < 400; $i++ ) {
			foreach ( $this->ranges_for_day( $member, $day ) as $r ) {
				$out[] = $r;
			}
			$day = $day->modify( '+1 day' );
		}
		return $out;
	}

	/**
	 * Werkblokken van een medewerker op een lokale dag, als Unix-tijden.
	 */
	private function ranges_for_day( array $member, \DateTimeImmutable $day ) {
		$date = $day->format( 'Y-m-d' );
		if ( isset( $member['exceptions'] ) && array_key_exists( $date, $member['exceptions'] ) ) {
			$spec = (array) $member['exceptions'][ $date ];
		} else {
			$spec = (array) ( $member['weekly'][ (int) $day->format( 'N' ) ] ?? array() );
		}
		$ranges = array();
		foreach ( $spec as $pair ) {
			$s = $this->at( $date, $pair[0] );
			$e = $this->at( $date, $pair[1] );
			if ( null !== $s && null !== $e && $e > $s ) {
				$ranges[] = array( $s, $e );
			}
		}
		usort(
			$ranges,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);
		return $ranges;
	}

	/**
	 * Lokale datum + uur (HH:MM, ook 24:00) naar Unix-tijd.
	 */
	private function at( $date, $hm ) {
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', (string) $hm, $m ) ) {
			return null;
		}
		$h   = (int) $m[1];
		$min = (int) $m[2];
		if ( $h > 24 || $min > 59 || ( 24 === $h && $min > 0 ) ) {
			return null;
		}
		$base = new \DateTimeImmutable( $date . ' 00:00', $this->tz );
		if ( 24 === $h ) {
			return $base->modify( '+1 day' )->getTimestamp();
		}
		return $base->setTime( $h, $min )->getTimestamp();
	}

	/**
	 * [ [DateTimeImmutable, DateTimeImmutable], … ] naar gesorteerde [ [int, int], … ].
	 */
	private function to_intervals( array $list ) {
		$out = array();
		foreach ( $list as $pair ) {
			$s = $pair[0] instanceof \DateTimeInterface ? $pair[0]->getTimestamp() : (int) $pair[0];
			$e = $pair[1] instanceof \DateTimeInterface ? $pair[1]->getTimestamp() : (int) $pair[1];
			if ( $e > $s ) {
				$out[] = array( $s, $e );
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);
		return $out;
	}

	/**
	 * Overlapt [s, e) met een bezet blok? Aansluitende blokken (einde = begin) overlappen niet.
	 */
	/** Intervallen met gewicht (aantal personen): [ [start, end, party], … ]. */
	private function to_weighted( array $list ) {
		$out = array();
		foreach ( $list as $row ) {
			$s = $row[0] instanceof \DateTimeInterface ? $row[0]->getTimestamp() : (int) $row[0];
			$e = $row[1] instanceof \DateTimeInterface ? $row[1]->getTimestamp() : (int) $row[1];
			if ( $e > $s ) {
				$out[] = array( $s, $e, max( 1, (int) ( $row[2] ?? 1 ) ) );
			}
		}
		return $out;
	}

	private function overlaps_any( $s, $e, array $busy ) {
		foreach ( $busy as $b ) {
			if ( $b[0] >= $e ) {
				break;
			}
			if ( $b[1] > $s ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Hoogste aantal gelijktijdige bezettingen binnen [s, e).
	 */
	private function max_concurrent( $s, $e, array $busy ) {
		$events = array();
		foreach ( $busy as $b ) {
			if ( $b[1] <= $s || $b[0] >= $e ) {
				continue;
			}
			$w        = isset( $b[2] ) ? max( 1, (int) $b[2] ) : 1;
			$events[] = array( max( $b[0], $s ), $w );
			$events[] = array( min( $b[1], $e ), -$w );
		}
		usort(
			$events,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
			}
		);
		$cur = 0;
		$max = 0;
		foreach ( $events as $ev ) {
			$cur += $ev[1];
			$max  = max( $max, $cur );
		}
		return $max;
	}
}
