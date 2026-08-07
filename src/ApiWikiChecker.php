<?php

namespace MediaWiki\Extension\WikiChecker;

use ApiBase;
use Exception;
use MailAddress;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use Title;
use UserMailer;
use WikitextContent;

class ApiWikiChecker extends ApiBase {

	/**
	 * @inheritDoc
	 */
	public function execute() {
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
				'error' => $e->getMessage()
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
		$num = rand( 100, 999 );
		$titleText = "Canasta-Wiki-Check-Temp-Page-{$num}";
		$title = Title::newFromText( $titleText );
		if ( !$title ) {
			throw new Exception( "Invalid page title generated: {$titleText}" );
		}

		while ( $title->exists() ) {
			$num = rand( 100, 999 );
			$titleText = "Canasta-Wiki-Check-Temp-Page-{$num}";
			$title = Title::newFromText( $titleText );
		}

		$pageFactory = MediaWikiServices::getInstance()->getWikiPageFactory();
		$page = $pageFactory->newFromTitle( $title );
		$content = new WikitextContent( "This is a temporary page created by the WikiChecker extension." );

		$updater = $page->newPageUpdater( $user );
		$updater->setContent( SlotRecord::MAIN, $content );
		$updater->saveRevision(
			CommentStoreComment::newUnsavedComment( "WikiChecker write test" )
		);

		if ( !$updater->wasSuccessful() ) {
			throw new Exception( "Failed to save page: " . $updater->getStatus()->getWikiText() );
		}

		if ( !$title->exists() ) {
			throw new Exception( "Page was saved but does not exist." );
		}

		$deleteStatus = $page->doDeleteArticleReal( "WikiChecker write test cleanup", $user );
		if ( !$deleteStatus->isOK() ) {
			throw new Exception( "Failed to delete page: " . $deleteStatus->getWikiText() );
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

		try {
			$num = rand( 100, 999 );
			$filename = "Canasta-Wiki-Check-Temp-File-{$num}.gif";
			$title = Title::makeTitleSafe( NS_FILE, $filename );

			$repoGroup = MediaWikiServices::getInstance()->getRepoGroup();
			while ( true ) {
				$file = $repoGroup->findFile( $title, [ 'latest' => true ] );
				if ( !$file || !$file->exists() ) {
					break;
				}
				$num = rand( 100, 999 );
				$filename = "Canasta-Wiki-Check-Temp-File-{$num}.gif";
				$title = Title::makeTitleSafe( NS_FILE, $filename );
			}

			$upload = new UploadFromLocalFile();
			$upload->initialize( $filename, $tmpPath, filesize( $tmpPath ) );

			$verifyStatus = $upload->verifyUpload();
			if ( $verifyStatus['status'] !== \UploadBase::OK ) {
				throw new Exception( "Upload verification failed: " . $upload->getVerificationErrorCode( $verifyStatus['status'] ) );
			}

			$uploadStatus = $upload->performUpload(
				"WikiChecker upload test",
				"WikiChecker upload test",
				true,
				$user
			);
			if ( !$uploadStatus->isOK() ) {
				throw new Exception( "Upload failed: " . $uploadStatus->getWikiText() );
			}

			$repoGroup->clearCache( $title );
			$file = $repoGroup->findFile( $title, [ 'latest' => true ] );
			if ( !$file || !$file->exists() ) {
				throw new Exception( "Uploaded file not found in repository." );
			}

			$thumb = $file->transform( [ 'width' => 120 ] );
			if ( !$thumb || $thumb->isError() ) {
				throw new Exception( "Thumbnail generation failed." );
			}

			$pageFactory = MediaWikiServices::getInstance()->getWikiPageFactory();
			$filePage = $pageFactory->newFromTitle( $title );
			$deleteStatus = $filePage->doDeleteArticleReal( "WikiChecker upload test cleanup", $user );
			if ( !$deleteStatus->isOK() ) {
				throw new Exception( "Failed to delete uploaded file: " . $deleteStatus->getWikiText() );
			}

			return [
				'file' => $filename,
				'message' => 'File uploaded, thumbnail verified, and deleted successfully.'
			];

		} finally {
			if ( file_exists( $tmpPath ) ) {
				unlink( $tmpPath );
			}
		}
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
