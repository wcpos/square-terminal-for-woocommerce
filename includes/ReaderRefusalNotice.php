<?php
/**
 * Reader refusal notice storage.
 *
 * @package WCPOS\WooCommercePOS\SquareTerminal
 */

namespace WCPOS\WooCommercePOS\SquareTerminal;

/** Readers that Square refused for Terminal API payments. */
final class ReaderRefusalNotice {
	/** Transient holding refused readers. */
	public const TRANSIENT = 'sqtwc_reader_refusals';

	/** Record a refusal, preserving a previously resolved label. */
	public static function record( string $device_id, string $label = '' ): void {
		if ( '' === $device_id ) {
			return;
		}
		$value               = self::all();
		$value[ $device_id ] = array(
			'label' => '' !== $label ? $label : ( $value[ $device_id ]['label'] ?? '' ),
			'time'  => time(),
		);
		set_transient( self::TRANSIENT, $value, WEEK_IN_SECONDS );
	}

	/** Whether a reader has already been recorded. */
	public static function has( string $device_id ): bool {
		return isset( self::all()[ $device_id ] );
	}

	/** Get all recorded refusals. */
	public static function all(): array {
		$value = get_transient( self::TRANSIENT );
		return is_array( $value ) ? $value : array();
	}

	/** Dismiss all recorded refusals. */
	public static function clear(): void {
		delete_transient( self::TRANSIENT );
	}
}
