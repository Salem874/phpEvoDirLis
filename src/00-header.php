<?php
/*
 * phpEvoDirLis — user-editable configuration.
 *
 * This is the ONLY file most operators need to touch. Edit the arguments
 * below, then re-run `php build.php` to regenerate the shipped index.php.
 * (Casual users may instead edit the equivalent block directly inside the
 * built index.php and simply not rebuild — see README.)
 *
 * Anything you don't set below keeps its safe default from src/Config.php.
 */

// ===== BEGIN USER CONFIG (safe to edit) =====
return new EvdirConfig(
    // The directory this script lists, relative to this file.
    startDirectory: '.',

    // Shown in the browser tab and page heading.
    pageTitle: 'Evoluted Directory Listing Script',

    // Require a password before the listing (and all actions) can be used.
    passwordProtect: false,

    // A password_hash() output — e.g. generate one with:
    //   php -r "echo password_hash('your-password', PASSWORD_DEFAULT), PHP_EOL;"
    // Leave empty while passwordProtect is false. If you turn passwordProtect
    // on, you MUST set this or the script fails closed (locks everyone out).
    passwordHash: '',

    // List sub-directories and allow browsing into them.
    showSubDirectories: true,

    // Show inline image thumbnails.
    showThumbnails: true,

    // Allow visitors to create new directories.
    enableDirectoryCreation: true,

    // Allow file uploads. Strongly recommended to also enable passwordProtect
    // if this is on, since uploads are a mutating, security-sensitive action.
    enableUploads: true,

    // Allow selecting and uploading more than one file at a time.
    enableMultiFileUploads: true,

    // Allow deleting files.
    enableFileDeletion: true,

    // Allow deleting directories. NOTE: deletion is RECURSIVE — it removes the
    // directory and everything inside it. There is no undo.
    enableDirectoryDeletion: true,

    // Automatically extract uploaded .zip files (still subject to the
    // extension/MIME allowlist and zip-slip protection per entry).
    enableUnzipping: true,

    // Show the filename filter box above the listing.
    enableFilterForm: true,

    // Restrict access to a fixed list of IP addresses. See $ipWhitelist below.
    enableIpWhitelist: false,
);
// ===== END USER CONFIG =====
