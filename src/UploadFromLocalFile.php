<?php

namespace MediaWiki\Extension\WikiChecker;

use UploadBase;

/**
 * Handles programmatic file upload verification and processing using local file paths.
 */
class UploadFromLocalFile extends UploadBase {

	/**
	 * Initialize the upload from a filename and local path
	 *
	 * @param string $name
	 * @param string $tempPath
	 * @param int $fileSize
	 */
	public function initialize( $name, $tempPath, $fileSize ) {
		$this->initializePathInfo( $name, $tempPath, $fileSize, false );
	}

	/**
	 * @inheritDoc
	 */
	public function initializeFromRequest( &$request ) {
	}

	/**
	 * @inheritDoc
	 */
	public function getSourceType() {
		return 'file';
	}
}
