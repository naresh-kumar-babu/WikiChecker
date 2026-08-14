<?php

namespace MediaWiki\Extension\WikiChecker;

use ApiBase;
use Exception;
use MailAddress;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use UploadBase;
use UserMailer;
use WikitextContent;

class ApiWikiChecker extends ApiBase {

	private const MAX_NAME_ATTEMPTS = 20;

	/**
	 * @inheritDoc
	 */
	public function execute() {
		$this->checkUserRightsAny( 'wikichecker-run' );

		$params = $this->extractRequestParams();
		$action = $params['checkaction'];
		$user = $this->getUser();

		try {
			if ( $action === 'createpage' ) {
				$result = $this->checkCreatePage( $user );
			} elseif ( $action === 'createfile' ) {
				$result = $this->checkCreateFile( $user );
			} elseif ( $action === 'sendemail' ) {
				$result = $this->checkSendEmail( $user );
			} else {
				$this->dieWithError( [ 'apierror-unrecognizedvalue', 'checkaction', $action ] );
				return;
			}

			$this->getResult()->addValue( null, $this->getModuleName(), [
				'status' => 'success',
				'details' => $result
			] );

		} catch ( Exception $e ) {
			$this->getResult()->addValue( null, $this->getModuleName(), [
				'status' => 'failure',
				'error' => 'An internal error occurred.'
			] );
		}
	}

	/**
	 * Create, verify, and delete a page.
	 *
	 * @param \User $user
	 * @return array
	 * @throws Exception
	 */
	private function checkCreatePage( $user ) {
		$title = null;
		$titleText = null;
		for ( $i = 0; $i < self::MAX_NAME_ATTEMPTS; $i++ ) {
			$num = rand( 100, 999 );
			$titleText = "Wiki-Check-Temp-Page-{$num}";
			$title = Title::newFromText( $titleText );
			if ( $title && !$title->exists() ) {
				break;
			}
			$title = null;
		}
		if ( $title === null ) {
			throw new Exception( "Could not find an unused page title after " . self::MAX_NAME_ATTEMPTS . " attempts." );
		}

		$services = MediaWikiServices::getInstance();
		$page = $services->getWikiPageFactory()->newFromTitle( $title );
		$created = false;

		try {
			$content = new WikitextContent( "This is a temporary page created by the WikiChecker extension." );
			$updater = $page->newPageUpdater( $user );
			$updater->setFlags( EDIT_FORCE_BOT );
			$updater->setContent( SlotRecord::MAIN, $content );
			$updater->saveRevision(
				CommentStoreComment::newUnsavedComment( "WikiChecker write test" )
			);

			if ( !$updater->wasSuccessful() ) {
				throw new Exception( 'Failed to save page.' );
			}
			if ( !$title->exists() ) {
				throw new Exception( "Page was saved but does not exist." );
			}
			$created = true;

		} finally {
			if ( $created ) {
				$deletePage = $services->getDeletePageFactory()->newDeletePage( $page, $user );
				$deleteStatus = $deletePage->deleteIfAllowed( "WikiChecker write test cleanup" );
				if ( !$deleteStatus->isGood() ) {
					throw new Exception( 'Failed to delete page.' );
				}
			}
		}

		return [
			'page' => $titleText,
			'message' => 'Page created, verified, and deleted successfully.'
		];
	}

	/**
	 * Upload, verify, render thumbnail for, and delete a file.
	 *
	 * @param \User $user
	 * @return array
	 * @throws Exception
	 */
	private function checkCreateFile( $user ) {
		$gifBytes = base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' );
		$tmpPath = tempnam( wfTempDir(), 'WikiCheckerUpload' );
		if ( $tmpPath === false || file_put_contents( $tmpPath, $gifBytes ) === false ) {
			throw new Exception( "Failed to write temporary upload file." );
		}

		$title = null;
		$filename = null;
		$uploadedFile = null;

		try {
			$services = MediaWikiServices::getInstance();
			$repoGroup = $services->getRepoGroup();

			for ( $i = 0; $i < self::MAX_NAME_ATTEMPTS; $i++ ) {
				$num = rand( 100, 999 );
				$candidate = "Wiki-Check-Temp-File-{$num}.gif";
				$candidateTitle = Title::makeTitleSafe( NS_FILE, $candidate );
				$existing = $repoGroup->findFile( $candidateTitle, [ 'latest' => true ] );
				if ( !$existing || !$existing->exists() ) {
					$filename = $candidate;
					$title = $candidateTitle;
					break;
				}
			}
			if ( $title === null ) {
				throw new Exception( "Could not find an unused file name after " . self::MAX_NAME_ATTEMPTS . " attempts." );
			}

			$upload = new UploadFromLocalFile();
			$upload->initialize( $filename, $tmpPath, filesize( $tmpPath ) );

			$isAllowed = UploadBase::isAllowed( $user );
			if ( $isAllowed !== true ) {
				throw new Exception( "User does not have permission to upload files: {$isAllowed}" );
			}

			$permErrors = $upload->verifyPermissions( $user );
			if ( $permErrors !== true ) {
				$msg = is_array( $permErrors ) ? implode( ', ', array_column( $permErrors, 0 ) ) : 'permission denied';
				throw new Exception( "Upload permission check failed: {$msg}" );
			}

			$verifyStatus = $upload->verifyUpload();
			if ( $verifyStatus['status'] !== UploadBase::OK ) {
				throw new Exception( 'Upload verification failed.' );
			}

			$uploadStatus = $upload->performUpload(
				"WikiChecker upload test",
				"WikiChecker upload test",
				true,
				$user
			);
			if ( !$uploadStatus->isOK() ) {
				throw new Exception( 'Upload failed.' );
			}

			$repoGroup->clearCache( $title );
			$uploadedFile = $repoGroup->findFile( $title, [ 'latest' => true ] );
			if ( !$uploadedFile || !$uploadedFile->exists() ) {
				throw new Exception( "Uploaded file not found in repository." );
			}

			$thumb = $uploadedFile->transform( [ 'width' => 120 ] );
			if ( !$thumb || $thumb->isError() ) {
				throw new Exception( "Thumbnail generation failed." );
			}

		} finally {
			if ( file_exists( $tmpPath ) ) {
				unlink( $tmpPath );
			}
			if ( $uploadedFile !== null ) {
				$deleteStatus = $uploadedFile->deleteFile( "WikiChecker upload test cleanup", $user );
				if ( !$deleteStatus->isGood() ) {
					throw new Exception( 'Failed to delete uploaded file.' );
				}

				DeferredUpdates::doUpdates();

				if ( $title !== null ) {
					$filePage = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $title );
					if ( $filePage->exists() ) {
						$deletePage = MediaWikiServices::getInstance()->getDeletePageFactory()->newDeletePage( $filePage, $user );
						$pageDeleteStatus = $deletePage->deleteIfAllowed( "WikiChecker upload test cleanup" );
						if ( !$pageDeleteStatus->isGood() ) {
							throw new Exception( 'Failed to delete file page.' );
						}
					}
				}
			}
		}

		return [
			'file' => $filename,
			'message' => 'File uploaded, thumbnail verified, and deleted successfully.'
		];
	}

	/**
	 * Send a test email to the current logged-in user.
	 *
	 * @param \User $user
	 * @return array
	 * @throws Exception
	 */
	private function checkSendEmail( $user ) {
		$userEmail = $user->getEmail();
		if ( !$userEmail || trim( $userEmail ) === '' ) {
			throw new Exception( "Current user does not have an email address configured." );
		}

		$to = MailAddress::newFromUser( $user );
		$mainConfig = MediaWikiServices::getInstance()->getMainConfig();
		$from = new MailAddress(
			$mainConfig->get( 'PasswordSender' ),
			$mainConfig->get( 'Sitename' )
		);

		$subject = "WikiChecker Email Test";
		$body = "This is a test email sent by the WikiChecker extension to verify email functionality.";

		$status = UserMailer::send( $to, $from, $subject, $body );
		if ( !$status->isGood() ) {
			throw new Exception( "Failed to send email: " . $status->getWikiText() );
		}

		return [
			'recipient' => $userEmail,
			'message' => 'Test email sent successfully.'
		];
	}

	/**
	 * @inheritDoc
	 */
	public function getAllowedParams() {
		return [
			'checkaction' => [
				ApiBase::PARAM_TYPE => [ 'createpage', 'createfile', 'sendemail' ],
				ApiBase::PARAM_REQUIRED => true,
			],
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function getExamplesMessages() {
		return [
			'action=wikichecker&checkaction=createpage' => 'apihelp-wikichecker-example-createpage',
			'action=wikichecker&checkaction=createfile' => 'apihelp-wikichecker-example-createfile',
			'action=wikichecker&checkaction=sendemail' => 'apihelp-wikichecker-example-sendemail',
		];
	}

	/**
	 * @inheritDoc
	 */
	public function mustBePosted() {
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function isWriteMode() {
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function needsToken() {
		return 'csrf';
	}
}
