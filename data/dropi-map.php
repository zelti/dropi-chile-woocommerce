<?php
/**
 * How Dropi names Chile's regions and communes.
 *
 * Regions: WooCommerce's state code without «CL-», the codes the official Dropi plugin sends.
 * Only RM has been tested against the API; the rest are pending confirmation by Dropi.
 *
 * Communes: Dropi's name is the official name in capitals without accents (Ñuñoa → NUNOA),
 * except for the ones listed here. Checked against all 346 communes with Dropi's coverage
 * spreadsheet (`tools/check-data.php`). An empty name means the commune has no name in Dropi
 * and cannot be sent.
 *
 * @package DropiChile
 */

defined( 'ABSPATH' ) || exit;

return array(
	'source'         => 'Planilla de cobertura de Dropi Chile, hoja «2025» (revisada el 2026-12-15)',

	'regions'        => array(
		'CL-AP' => 'AP',
		'CL-TA' => 'TA',
		'CL-AN' => 'AN',
		'CL-AT' => 'AT',
		'CL-CO' => 'CO',
		'CL-VS' => 'VS',
		'CL-RM' => 'RM',
		'CL-LI' => 'LI',
		'CL-ML' => 'ML',
		'CL-NB' => 'NB',
		'CL-BI' => 'BI',
		'CL-AR' => 'AR',
		'CL-LR' => 'LR',
		'CL-LL' => 'LL',
		'CL-AI' => 'AI',
		'CL-MA' => 'MA',
	),

	// Region codes confirmed against the Dropi API.
	'tested_regions' => array( 'CL-RM' ),

	// CUT code => name in Dropi, only where it is not the official name in capitals without accents.
	'communes'       => array(
		'04105' => 'PAIGUANO',   // Paihuano.
		'05502' => 'CALERA',     // La Calera.
		'05703' => 'LLAILLAY',   // Llay-Llay.
		'06204' => 'MARCHIHUE',  // Marchigüe.
		'16207' => 'TREHUACO',   // Treguaco.
		'09121' => 'CHOL CHOL',  // Cholchol.
		'11302' => 'OHIGGINS',   // O'Higgins.
		// Olivar: the spreadsheet only has two of its localities, «OLIVAR - ALTO» and
		// «OLIVAR - BAJO», both without coverage. No name until Dropi says otherwise.
		'06111' => '',
	),
);
