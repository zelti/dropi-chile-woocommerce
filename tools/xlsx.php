<?php
/**
 * Minimal .xlsx reader for the development tools (no library needed).
 *
 * @package DropiChile
 */

namespace DropiChile\Tools;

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
