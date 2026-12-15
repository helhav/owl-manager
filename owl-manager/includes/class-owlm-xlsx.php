<?php
/**
 * Minimal läsare och skrivare för .xlsx utan externa bibliotek.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Xlsx {

	/**
	 * Läser första bladet i en xlsx-fil.
	 *
	 * @param string $path Sökväg till filen.
	 * @return array<int,array<int,string>> Rader med kolumnindex från 0.
	 * @throws RuntimeException Om filen inte går att läsa.
	 */
	public static function read_first_sheet( $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new RuntimeException( 'Servern saknar stöd för ZipArchive.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			throw new RuntimeException( 'Filen gick inte att öppna som Excel.' );
		}

		$shared = array();
		$xml    = $zip->getFromName( 'xl/sharedStrings.xml' );
		if ( false !== $xml ) {
			$doc = self::load_xml( $xml );
			foreach ( $doc->si as $si ) {
				$shared[] = self::rich_text( $si );
			}
		}

		$sheet_path = self::first_sheet_path( $zip );
		$xml        = $zip->getFromName( $sheet_path );
		$zip->close();
		if ( false === $xml ) {
			throw new RuntimeException( 'Hittade inget kalkylblad i filen.' );
		}

		$doc  = self::load_xml( $xml );
		$rows = array();
		foreach ( $doc->sheetData->row as $row ) {
			$r     = (int) $row['r'] - 1;
			$cells = array();
			foreach ( $row->c as $c ) {
				$col  = self::col_index( preg_replace( '/\d+/', '', (string) $c['r'] ) );
				$type = (string) $c['t'];
				if ( 's' === $type ) {
					$val = $shared[ (int) $c->v ] ?? '';
				} elseif ( 'inlineStr' === $type ) {
					$val = self::rich_text( $c->is );
				} else {
					$val = (string) $c->v;
				}
				$cells[ $col ] = trim( $val );
			}
			$rows[ $r ] = $cells;
		}
		ksort( $rows );
		return $rows;
	}

	/**
	 * Skriver en enkel xlsx med ett blad.
	 *
	 * @param string $path  Sökväg att skriva till.
	 * @param string $title Bladets namn.
	 * @param array  $rows  Rader. Ett värde som är int/float skrivs som tal, allt annat som text.
	 * @param array  $bold_rows Radindex (från 0) som ska vara feta.
	 */
	public static function write( $path, $title, array $rows, array $bold_rows = array() ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'Kunde inte skapa exportfilen.' );
		}

		$sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
		foreach ( array_values( $rows ) as $ri => $row ) {
			$rn     = $ri + 1;
			$style  = in_array( $ri, $bold_rows, true ) ? ' s="1"' : '';
			$sheet .= '<row r="' . $rn . '">';
			foreach ( array_values( $row ) as $ci => $val ) {
				if ( null === $val || '' === $val ) {
					continue;
				}
				$ref = self::col_letter( $ci ) . $rn;
				if ( is_int( $val ) || is_float( $val ) ) {
					$sheet .= '<c r="' . $ref . '"' . $style . '><v>' . $val . '</v></c>';
				} else {
					$sheet .= '<c r="' . $ref . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">'
						. self::esc( (string) $val ) . '</t></is></c>';
				}
			}
			$sheet .= '</row>';
		}
		$sheet .= '</sheetData></worksheet>';

		$zip->addFromString(
			'[Content_Types].xml',
			'<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			. '<Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
			. '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
			. '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
			. '</Types>'
		);
		$zip->addFromString(
			'_rels/.rels',
			'<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
			. '</Relationships>'
		);
		$zip->addFromString(
			'xl/workbook.xml',
			'<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			. '<sheets><sheet name="' . self::esc( mb_substr( $title, 0, 31 ) ) . '" sheetId="1" r:id="rId1"/></sheets></workbook>'
		);
		$zip->addFromString(
			'xl/_rels/workbook.xml.rels',
			'<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
			. '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
			. '</Relationships>'
		);
		$zip->addFromString(
			'xl/styles.xml',
			'<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
			. '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
			. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
			. '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
			. '</styleSheet>'
		);
		$zip->addFromString( 'xl/worksheets/sheet1.xml', $sheet );
		$zip->close();
	}

	/**
	 * Gör om ett Excel-datum (serienummer) eller en textsträng till Y-m-d.
	 */
	public static function to_date( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		if ( preg_match( '/^\d{4}$/', $value ) ) {
			return $value . '-01-01';
		}
		if ( is_numeric( $value ) && (float) $value > 1000 && (float) $value < 100000 ) {
			$ts = ( (int) $value - 25569 ) * 86400;
			return gmdate( 'Y-m-d', $ts );
		}
		if ( preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})/', $value, $m ) ) {
			return sprintf( '%04d-%02d-%02d', $m[1], $m[2], $m[3] );
		}
		if ( preg_match( '/^(\d{1,2})[\/.](\d{1,2})[\/.](\d{4})$/', $value, $m ) ) {
			return sprintf( '%04d-%02d-%02d', $m[3], $m[2], $m[1] );
		}
		return null;
	}

	public static function col_letter( $index ) {
		$s = '';
		for ( $n = $index + 1; $n > 0; $n = intdiv( $n - 1, 26 ) ) {
			$s = chr( 65 + ( ( $n - 1 ) % 26 ) ) . $s;
		}
		return $s;
	}

	private static function col_index( $letters ) {
		$n = 0;
		foreach ( str_split( strtoupper( $letters ) ) as $ch ) {
			$n = $n * 26 + ( ord( $ch ) - 64 );
		}
		return $n - 1;
	}

	private static function first_sheet_path( ZipArchive $zip ) {
		$wb   = $zip->getFromName( 'xl/workbook.xml' );
		$rels = $zip->getFromName( 'xl/_rels/workbook.xml.rels' );
		if ( false === $wb || false === $rels ) {
			return 'xl/worksheets/sheet1.xml';
		}
		$wb_doc = self::load_xml( $wb );
		$first  = $wb_doc->sheets->sheet[0] ?? null;
		if ( ! $first ) {
			return 'xl/worksheets/sheet1.xml';
		}
		$rid = (string) $first->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' )['id'];
		foreach ( self::load_xml( $rels )->Relationship as $rel ) {
			if ( (string) $rel['Id'] === $rid ) {
				$target = ltrim( (string) $rel['Target'], '/' );
				return str_starts_with( $target, 'xl/' ) ? $target : 'xl/' . $target;
			}
		}
		return 'xl/worksheets/sheet1.xml';
	}

	private static function rich_text( $node ) {
		if ( isset( $node->t ) ) {
			return (string) $node->t;
		}
		$out = '';
		foreach ( $node->r as $run ) {
			$out .= (string) $run->t;
		}
		return $out;
	}

	private static function load_xml( $xml ) {
		$prev = libxml_use_internal_errors( true );
		$doc  = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET );
		libxml_use_internal_errors( $prev );
		if ( false === $doc ) {
			throw new RuntimeException( 'Excelfilen är skadad.' );
		}
		return $doc;
	}

	private static function esc( $text ) {
		$text = preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $text );
		return htmlspecialchars( $text, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}
}
