<?php
/**
 * Marge per opdracht (C5): begroot, werkelijk en verschil per dossier. Alleen voor wie kostprijzen mag zien
 * (Access::can_see_costs, R1 in de domeinlaag): voor iedereen anders geeft for_dossier() null.
 *
 * Begroot = de aanvaarde offertes van het dossier (aanvaarde versie, ondertekende keuze: vaste regels + gekozen pakket +
 * gekozen extra's), omzet excl. btw en kostprijs uit Quotes::costs(). Werkelijk = de niet geannuleerde werkbonnen
 * (factureerbare regels zoals Workorders::totals), kostprijs per regel; een offerteregel zonder eigen kostprijs krijgt die
 * van de offerte (vingerafdruk van de regel in de aanvaarde versie). Ontbreekt een kostprijs, dan is het resultaat
 * onvolledig en telt de regel als 0: het scherm zegt hoeveel regels het zijn.
 *
 * Bedragen in centen, excl. btw.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Margeberekening.
 */
final class Margin {

	/**
	 * Marge van een dossier.
	 *
	 * @param int $dossier_id Dossier.
	 * @return array|null null zonder recht op kosten; anders [ budget, actual, diff ] (budget/actual null als er niets is).
	 */
	public static function for_dossier( $dossier_id ) {
		if ( ! Access::can_see_costs() ) {
			return null;
		}
		$budget = self::budget( (int) $dossier_id );
		$actual = self::actual( (int) $dossier_id );
		$diff   = null;
		if ( $budget && $actual ) {
			$diff = array(
				'revenue' => $actual['revenue'] - $budget['revenue'],
				'cost'    => $actual['cost'] - $budget['cost'],
				'margin'  => $actual['margin'] - $budget['margin'],
			);
		}
		return array(
			'budget' => $budget,
			'actual' => $actual,
			'diff'   => $diff,
		);
	}

	/**
	 * Marge in procent van de omzet (één decimaal), null bij omzet 0.
	 *
	 * @param int $margin  Marge.
	 * @param int $revenue Omzet.
	 * @return float|null
	 */
	public static function pct( $margin, $revenue ) {
		return (int) $revenue ? round( (int) $margin * 100 / (int) $revenue, 1 ) : null;
	}

	/**
	 * Ondertekende keuze van een aanvaarde offerte: [ ref-achtervoegsel => regel ], zelfde sleutels als Workorders::quote_lines.
	 *
	 * @param array $q Offerte.
	 * @return array|null null als de offerte niet (meer) aanvaard is of de versie aangetast is.
	 */
	public static function chosen_lines( array $q ) {
		$ver = (int) $q['accepted_version'];
		if ( 'accepted' !== $q['status'] || ! $ver ) {
			return null;
		}
		$v = Quotes::version( (int) $q['id'], $ver );
		$a = Quotes::decision( (int) $q['id'], $ver );
		if ( ! $v || ! $v['intact'] || ! $a || 'accepted' !== $a['decision'] ) {
			return null;
		}
		$c      = $v['data'];
		$det    = json_decode( (string) $a['details'], true ) ?: array();
		$option = (string) ( $det['option'] ?? $q['accepted_option'] );
		$extras = array_map( 'strval', (array) ( $det['extras'] ?? array() ) );
		$out    = array();
		foreach ( (array) ( $c['lines'] ?? array() ) as $i => $l ) {
			$out[ 'l' . $i ] = $l;
		}
		foreach ( (array) ( $c['packages'] ?? array() ) as $p ) {
			if ( (string) $p['key'] === $option ) {
				foreach ( (array) $p['lines'] as $i => $l ) {
					$out[ $p['key'] . ':' . $i ] = $l;
				}
			}
		}
		foreach ( (array) ( $c['extras'] ?? array() ) as $x ) {
			if ( in_array( (string) $x['key'], $extras, true ) ) {
				$out[ (string) $x['key'] ] = $x;
			}
		}
		return $out;
	}

	/**
	 * Begroot: som over de aanvaarde offertes van het dossier.
	 *
	 * @param int $dossier_id Dossier.
	 * @return array|null [ revenue, cost, margin, pct, missing, quotes ]
	 */
	private static function budget( $dossier_id ) {
		$rev     = 0;
		$cost    = 0;
		$missing = 0;
		$numbers = array();
		foreach ( Quotes::for_dossier( $dossier_id ) as $q ) {
			$lines = self::chosen_lines( $q );
			if ( null === $lines ) {
				continue;
			}
			$map       = Quotes::costs( $q );
			$numbers[] = (string) $q['number'];
			foreach ( $lines as $l ) {
				$rev += (int) $l['total'];
				$c    = Quotes::line_cost_total( $map, $l );
				if ( null === $c ) {
					++$missing;
				} else {
					$cost += $c;
				}
			}
		}
		if ( ! $numbers ) {
			return null;
		}
		return array(
			'revenue' => $rev,
			'cost'    => $cost,
			'margin'  => $rev - $cost,
			'pct'     => self::pct( $rev - $cost, $rev ),
			'missing' => $missing,
			'quotes'  => $numbers,
		);
	}

	/**
	 * Kostprijs per eenheid van offerteregels per ref (q<id>v<versie>:<achtervoegsel>), voor regels zonder eigen kostprijs.
	 *
	 * @param array $quote_ids Offerte-id's van de werkbonnen.
	 * @return array<string,int>
	 */
	private static function quote_unit_costs( array $quote_ids ) {
		$out = array();
		foreach ( array_unique( array_map( 'intval', $quote_ids ) ) as $qid ) {
			$q = $qid ? Quotes::get( $qid ) : null;
			if ( ! $q ) {
				continue;
			}
			$map = Quotes::costs( $q );
			if ( ! $map ) {
				continue;
			}
			foreach ( Quotes::versions( $qid ) as $v ) {
				$c = json_decode( (string) $v['content'], true ) ?: array();
				if ( ! hash_equals( (string) $v['sha256'], hash( 'sha256', (string) $v['content'] ) ) ) {
					continue;
				}
				$pre = 'q' . $qid . 'v' . (int) $v['version'] . ':';
				foreach ( (array) ( $c['lines'] ?? array() ) as $i => $l ) {
					$u = Quotes::line_cost( $map, $l );
					if ( null !== $u ) {
						$out[ $pre . 'l' . $i ] = $u;
					}
				}
				foreach ( (array) ( $c['packages'] ?? array() ) as $p ) {
					foreach ( (array) $p['lines'] as $i => $l ) {
						$u = Quotes::line_cost( $map, $l );
						if ( null !== $u ) {
							$out[ $pre . $p['key'] . ':' . $i ] = $u;
						}
					}
				}
				foreach ( (array) ( $c['extras'] ?? array() ) as $x ) {
					$u = Quotes::line_cost( $map, $x );
					if ( null !== $u ) {
						$out[ $pre . $x['key'] ] = $u;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Kostprijs per eenheid van een werkbonregel: eigen kostprijs, anders die van de offerteregel (null = onbekend).
	 *
	 * @param array $l     Werkbonregel.
	 * @param array $fallb Kostprijzen per ref.
	 * @return int|null
	 */
	public static function unit_cost( array $l, array $fallb ) {
		if ( null !== $l['cost_cents'] ) {
			return (int) $l['cost_cents'];
		}
		if ( 'quote' === $l['source'] && isset( $fallb[ (string) $l['ref'] ] ) ) {
			return (int) $fallb[ (string) $l['ref'] ];
		}
		return null;
	}

	/**
	 * Marge van één werkbon (factureerbare regels). Zonder recht op kosten: null.
	 *
	 * @param array      $w     Werkbon.
	 * @param array|null $lines Regels (anders opgehaald).
	 * @param array|null $fallb Kostprijzen per ref (anders uit de offerte van de werkbon).
	 * @return array|null [ revenue, cost, margin, pct, missing ]
	 */
	public static function workorder( array $w, $lines = null, $fallb = null ) {
		if ( ! Access::can_see_costs() ) {
			return null;
		}
		$lines   = null === $lines ? Workorders::lines( (int) $w['id'] ) : $lines;
		$fallb   = null === $fallb ? self::quote_unit_costs( array( (int) $w['quote_id'] ) ) : $fallb;
		$rev     = (int) Workorders::totals( $lines )['excl'];
		$cost    = 0;
		$missing = 0;
		foreach ( $lines as $l ) {
			if ( ! Workorders::billable( $l ) ) {
				continue;
			}
			$u = self::unit_cost( $l, $fallb );
			if ( null === $u ) {
				++$missing;
				continue;
			}
			$l['cost_cents'] = $u;
			$cost           += Workorders::cost_total( array( $l ) );
		}
		return array(
			'revenue' => $rev,
			'cost'    => $cost,
			'margin'  => $rev - $cost,
			'pct'     => self::pct( $rev - $cost, $rev ),
			'missing' => $missing,
		);
	}

	/**
	 * Werkelijk: som over de niet geannuleerde werkbonnen van het dossier.
	 *
	 * @param int $dossier_id Dossier.
	 * @return array|null [ revenue, cost, margin, pct, missing, open, workorders ]
	 */
	private static function actual( $dossier_id ) {
		$wos = array_values(
			array_filter(
				Workorders::for_dossier( $dossier_id ),
				static function ( $w ) {
					return 'cancelled' !== $w['status'];
				}
			)
		);
		if ( ! $wos ) {
			return null;
		}
		$fallb = self::quote_unit_costs( array_column( $wos, 'quote_id' ) );
		$out   = array(
			'revenue'    => 0,
			'cost'       => 0,
			'missing'    => 0,
			'open'       => 0,
			'workorders' => count( $wos ),
		);
		foreach ( $wos as $w ) {
			if ( 'done' !== $w['status'] ) {
				++$out['open'];
			}
			$m               = self::workorder( $w, null, $fallb );
			$out['revenue'] += $m['revenue'];
			$out['cost']    += $m['cost'];
			$out['missing'] += $m['missing'];
		}
		$out['margin'] = $out['revenue'] - $out['cost'];
		$out['pct']    = self::pct( $out['margin'], $out['revenue'] );
		return $out;
	}
}
