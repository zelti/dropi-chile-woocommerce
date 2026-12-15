<?php
/**
 * Checks the plugin's commune data. Development only: not shipped in the plugin's zip.
 *
 * Usage, from the WordPress root, with the plugin active:
 *
 *     wp eval-file wp-content/plugins/dropi-chile-woocommerce/tools/check-data.php \
 *         [dropi=<coverage.xlsx>] [cut=<cut.csv>]
 *
 * - Always: data/regions-communes.json has 16 regions and 346 unique CUT codes, every region
 *   is a WooCommerce state and has a Dropi code, and every commune has a name in Dropi or is
 *   marked without one.
 * - dropi=: Dropi's coverage spreadsheet (first sheet, header row with COMUNA and REGION).
 *   Every name in Dropi must be a row of the spreadsheet.
 * - cut=: the current CUT table as CSV, one commune per line: code,name. Codes and names
 *   must match data/regions-communes.json.
 *
 * Exits with an error when something does not match.
 *
 * @package DropiChile
 */

namespace DropiChile\Tools;

use DropiChile\Communes;
use DropiChile\Dropi_Map;
use WP_CLI;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Rows of the first sheet of an .xlsx file, each one column letter => text.
 *
 * @param string $path File path.
 * @return array<int, array<string, string>>
 */
function read_xlsx( string $path ): array {
	$zip = new ZipArchive();
	if ( true !== $zip->open( $path ) ) {
		WP_CLI::error( sprintf( 'No se pudo abrir %s.', $path ) );
	}

	$strings = array();
	$shared  = $zip->getFromName( 'xl/sharedStrings.xml' );
	if ( false !== $shared ) {
		$xml = simplexml_load_string( $shared );
		foreach ( $xml->si as $item ) {
			$text = '';
			foreach ( $item->xpath( './/*[local-name()="t"]' ) as $t ) {
				$text .= (string) $t;
			}
			$strings[] = $text;
		}
	}

	// First sheet listed in the workbook, through its relationship.
	$workbook = simplexml_load_string( (string) $zip->getFromName( 'xl/workbook.xml' ) );
	$rels     = simplexml_load_string( (string) $zip->getFromName( 'xl/_rels/workbook.xml.rels' ) );
	$sheet    = $workbook->sheets->sheet[0];
	$rel_id   = (string) $sheet->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' )['id'];
	$target   = '';
	foreach ( $rels->Relationship as $rel ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XML element name.
		if ( (string) $rel['Id'] === $rel_id ) {
			$target = ltrim( (string) $rel['Target'], '/' );
		}
	}
	$target = str_starts_with( $target, 'xl/' ) ? $target : 'xl/' . $target;

	$rows = array();
	$data = simplexml_load_string( (string) $zip->getFromName( $target ) );
	foreach ( $data->sheetData->row as $row ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XML element name.
		$values = array();
		foreach ( $row->c as $cell ) {
			$column = preg_replace( '/\d+/', '', (string) $cell['r'] );
			$type   = (string) $cell['t'];
			if ( 's' === $type ) {
				$value = $strings[ (int) $cell->v ] ?? '';
			} elseif ( 'inlineStr' === $type ) {
				$value = (string) $cell->is->t;
			} else {
				$value = (string) $cell->v;
			}
			$values[ $column ] = trim( $value );
		}
		$rows[] = $values;
	}
	$zip->close();

	return $rows;
}

/**
 * Runs the checks.
 *
 * @param string[] $args eval-file arguments: dropi=<path>, cut=<path>.
 */
function check( array $args ): void {
	$options = array();
	foreach ( $args as $arg ) {
		[ $key, $value ] = array_pad( explode( '=', $arg, 2 ), 2, '' );
		$options[ $key ] = $value;
	}

	$errors   = array();
	$regions  = Communes::regions();
	$wc       = WC()->countries->get_states( 'CL' );
	$map      = Dropi_Map::defaults();
	$cuts     = array();
	$no_names = array();

	if ( 16 !== count( $regions ) ) {
		$errors[] = sprintf( 'Hay %d regiones; se esperaban 16.', count( $regions ) );
	}
	foreach ( $regions as $state => $region ) {
		if ( ! isset( $wc[ $state ] ) ) {
			$errors[] = sprintf( 'La región %s no es un estado de WooCommerce.', $state );
		}
		if ( '' === Dropi_Map::region( $state ) ) {
			$errors[] = sprintf( 'La región %s no tiene código en Dropi.', $state );
		}
		foreach ( $region['communes'] as $cut => $name ) {
			$cut = (string) $cut;
			if ( isset( $cuts[ $cut ] ) ) {
				$errors[] = sprintf( 'El código CUT %s está repetido.', $cut );
			}
			$cuts[ $cut ] = $name;
			if ( ! isset( $map[ $cut ] ) ) {
				$errors[] = sprintf( 'La comuna %s (%s) no tiene nombre en Dropi ni está marcada sin nombre.', $name, $cut );
			} elseif ( '' === $map[ $cut ] ) {
				$no_names[] = sprintf( '%s (%s)', $name, $cut );
			}
		}
	}
	if ( 346 !== count( $cuts ) ) {
		$errors[] = sprintf( 'Hay %d comunas; se esperaban 346.', count( $cuts ) );
	}

	WP_CLI::log( sprintf( '%d regiones, %d comunas. Sin nombre en Dropi: %s.', count( $regions ), count( $cuts ), $no_names ? implode( ', ', $no_names ) : 'ninguna' ) );

	// Dropi's coverage spreadsheet.
	if ( ! empty( $options['dropi'] ) ) {
		$rows   = read_xlsx( $options['dropi'] );
		$header = null;
		$names  = array();
		foreach ( $rows as $row ) {
			if ( null === $header ) {
				if ( in_array( 'COMUNA', $row, true ) ) {
					$header = array_search( 'COMUNA', $row, true );
				}
				continue;
			}
			if ( '' !== ( $row[ $header ] ?? '' ) ) {
				$names[ $row[ $header ] ] = true;
			}
		}
		if ( null === $header ) {
			WP_CLI::error( 'La planilla no tiene una fila de encabezados con COMUNA.' );
		}

		$used = array();
		foreach ( $map as $cut => $dropi_name ) {
			if ( '' === $dropi_name ) {
				continue;
			}
			if ( isset( $names[ $dropi_name ] ) ) {
				$used[ $dropi_name ] = true;
			} else {
				$errors[] = sprintf( 'La comuna %s (%s) se llama %s en el plugin, pero no está en la planilla de Dropi.', $cuts[ $cut ] ?? $cut, $cut, $dropi_name );
			}
		}

		$others = array_diff_key( $names, $used );
		WP_CLI::log( sprintf( 'Planilla de Dropi: %d filas, %d usadas.', count( $names ), count( $used ) ) );
		if ( $others ) {
			WP_CLI::log( 'Filas de la planilla que no son el nombre de ninguna comuna (localidades o nombres nuevos, revisar): ' . implode( ', ', array_keys( $others ) ) );
		}
	}

	// Current CUT table.
	if ( ! empty( $options['cut'] ) ) {
		$table  = array();
		$handle = fopen( $options['cut'], 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Development tool reading a local file.
		if ( false === $handle ) {
			WP_CLI::error( sprintf( 'No se pudo abrir %s.', $options['cut'] ) );
		}
		while ( false !== ( $line = fgetcsv( $handle, null, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reading line by line.
			$code = str_pad( trim( (string) ( $line[0] ?? '' ) ), 5, '0', STR_PAD_LEFT );
			if ( ctype_digit( $code ) && isset( $line[1] ) ) {
				$table[ $code ] = trim( $line[1] );
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See fopen.

		foreach ( array_diff_key( $table, $cuts ) as $code => $name ) {
			$errors[] = sprintf( 'Comuna nueva en la tabla CUT: %s (%s).', $name, $code );
		}
		foreach ( array_diff_key( $cuts, $table ) as $code => $name ) {
			$errors[] = sprintf( 'La comuna %s (%s) ya no está en la tabla CUT.', $name, $code );
		}
		foreach ( array_intersect_key( $table, $cuts ) as $code => $name ) {
			if ( Communes::normalize( $name ) !== Communes::normalize( $cuts[ $code ] ) ) {
				$errors[] = sprintf( 'El código %s se llama %s en la tabla CUT y %s en el plugin.', $code, $name, $cuts[ $code ] );
			}
		}
		WP_CLI::log( sprintf( 'Tabla CUT: %d comunas.', count( $table ) ) );
	}

	foreach ( $errors as $error ) {
		WP_CLI::warning( $error );
	}
	if ( $errors ) {
		WP_CLI::error( sprintf( '%d diferencias.', count( $errors ) ) );
	}
	WP_CLI::success( 'Los datos de comunas están al día.' );
}

check( isset( $args ) ? (array) $args : array() );
