# WikiChecker Extension

**WikiChecker** is a MediaWiki extension designed to perform write/mutation verification checks against a MediaWiki instance. It provides an action API endpoint to verify page creation, file uploads, thumbnail generation, and email delivery on the wiki.

---

## Features
* **Page Verification (`createpage`)**: Tests database write capability by creating, saving, and verifying a wikitext page, followed by a clean deletion.
* **File Verification (`createfile`)**: Tests local/cloud file repository storage and image processing libraries by uploading a transparent 1x1 GIF, generating a thumbnail, and cleaning up both the database and files.
* **Email Verification (`sendemail`)**: Tests wiki mail server configuration by sending a verification email to the requesting user's configured email address.
* **CSRF Protected**: Requires standard CSRF tokens for all mutation checks.
* **Randomized Names**: Randomly generates suffix identifiers to avoid collision or overwriting existing pages/files.

---

## Installation
1. Download the extension and place it in the `extensions/` directory.
2. Enable the extension in your `LocalSettings.php` file:
   ```php
   wfLoadExtension( 'WikiChecker' );
   ```

---

## API Usage

All verification checks are performed via HTTP `POST` requests to the MediaWiki Action API (`api.php`) using the `wikichecker` module.

### Authentication & Authorization
Since the module performs write operations on the wiki, requests must be authenticated with appropriate user permissions (e.g. `writeapi`) and include a valid `csrf` token obtained via `action=query&meta=tokens`.

### 1. Page Write Check (`createpage`)
* **Method**: `POST`
* **Endpoint**: `api.php`
* **Parameters**:
  * `action=wikichecker`
  * `checkaction=createpage`
  * `token=<CSRF_TOKEN>`
  * `format=json`

#### Successful Response:
```json
{
  "wikichecker": {
    "status": "success",
    "details": {
      "page": "Canasta-Wiki-Check-Temp-Page-482",
      "message": "Page created, verified, and deleted successfully."
    }
  }
}
```

---

### 2. File Upload & Thumbnail Check (`createfile`)
* **Method**: `POST`
* **Endpoint**: `api.php`
* **Parameters**:
  * `action=wikichecker`
  * `checkaction=createfile`
  * `token=<CSRF_TOKEN>`
  * `format=json`

#### Successful Response:
```json
{
  "wikichecker": {
    "status": "success",
    "details": {
      "file": "Canasta-Wiki-Check-Temp-File-719.gif",
      "message": "File uploaded, thumbnail verified, and deleted successfully."
    }
  }
}
```

---

### 3. Email Delivery Check (`sendemail`)
* **Method**: `POST`
* **Endpoint**: `api.php`
* **Parameters**:
  * `action=wikichecker`
  * `checkaction=sendemail`
  * `token=<CSRF_TOKEN>`
  * `format=json`

#### Successful Response:
```json
{
  "wikichecker": {
    "status": "success",
    "details": {
      "recipient": "user@example.com",
      "message": "Test email sent successfully."
    }
  }
}
```