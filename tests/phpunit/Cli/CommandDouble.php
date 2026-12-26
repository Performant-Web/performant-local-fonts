<?php
/**
 * A Cli\Command whose output and exit code are recorded, so no WP_CLI is needed.
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Cli;

use Performant\LocalFonts\Cli\Command;

/**
 * Records instead of printing.
 */
class CommandDouble extends Command {

	/**
	 * Printed lines.
	 *
	 * @var string[]
	 */
	public $lines = array();

	/**
	 * Printed table rows.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public $rows = array();

	/**
	 * The halt code, or null.
	 *
	 * @var int|null
	 */
	public $halted = null;

	protected function line( string $text ): void {
		$this->lines[] = $text;
	}

	protected function fail( string $text ): void {
		$this->lines[] = 'Error: ' . $text;
		$this->halted  = 1;
	}

	protected function halt( int $code ): void {
		$this->halted = $code;
	}

	protected function confirm( string $question ): void {
		$this->lines[] = $question;
	}

	protected function table( array $rows, array $fields, string $format ): void {
		unset( $fields, $format );
		$this->rows = array_merge( $this->rows, $rows );
	}
}
