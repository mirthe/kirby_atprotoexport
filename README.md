# Kirby ATProto Publisher

A Kirby CMS plugin to export blog posts and publish their metadata to AT Protocol (ATProto), making it possible to share content on services such as Bluesky and Eurosky.

## About Standard.site

[Standard.site](https://standard.site/) provides shared lexicons for long-form publishing on the AT Protocol (ATProto).

It defines a common format for publications (`site.standard.publication`) and individual articles (`site.standard.document`), making blog content easier to discover, index and share across platforms in the AT Protocol ecosystem.

This plugin publishes Kirby blog posts as Standard.site documents, linking them to an existing publication record. This allows other ATProto-compatible platforms to discover and display your content.

Learn more: https://standard.site/

## Features

- Export Kirby blog posts to JSON.
- Select posts by publication date or tag.
- Include metadata such as title, description, category, tags and publication date.
- Derive stable 13-character ATProto document keys from Kirby page UUIDs.
- Publish records using the ATProto API.
- Automatically detect existing records and update them when necessary.
- Batch record creation and updates using `com.atproto.repo.applyWrites`.
- Preview and remove duplicate documents by title and publication date.

## Requirements

- Kirby CMS 5.x
- PHP with cURL enabled
- An account on an ATProto-compatible service (such as Bluesky or Eurosky)

No external Composer dependencies are required.

## Installation

Install as a Git submodule:

```bash
git submodule add https://github.com/mirthe/kirby_atprotoexport.git site/plugins/atprotoexport
```

Alternatively, clone the repository directly into `site/plugins/`.

## Configuration

Add the following configuration to your Kirby configuration file (`config.php`):

Set `repo` to the identifier part of your PLC DID, without the `did:plc:` prefix.

```php
return [
    'atprotoexport' => [
        'repo'        => 'your-repository-id',
        'publication' => 'your-publication-record-key',
        'pds'         => 'https://eurosky.social',
        'identifier'  => 'your-handle',
        'password'    => 'your-app-password'
    ]
];
```

Use an app password rather than your regular account password whenever possible.

## Export

The exporter collects blog posts from the Kirby site and generates a JSON file named:

`atprotoexport-export.json`

The export contains:

- Repository identifier
- Collection (record type)
- Records containing:
  - Record key (stable TID derived from the Kirby UUID)
  - Record type
  - Site URL
  - Title
  - Description
  - Category and tags
  - Page path
  - Publication date

The publishing endpoint is available through the Kirby panel:

`/atprotoexport/export`

### Selecting posts

The export supports two selection methods:

- **Date:** export posts published on or after a specified date.
- **Tag:** export posts containing a specified tag.

The selection method and its parameters can be configured in the export script. Default exports the last 10 posts.

## Publishing

Publishing uses the ATProto API.

The plugin:

1. Authenticates with the configured PDS using `com.atproto.server.createSession`.
2. Checks whether each record already exists using `com.atproto.repo.getRecord`.
3. Creates or updates records using `com.atproto.repo.applyWrites`.

The publishing endpoint is available through the Kirby panel:

`/atprotoexport/publish`

The export, publishing and deduplication routes are restricted to authenticated panel administrators.

The duplicate cleanup page is available at `/atprotoexport/dedupe`. It groups
records in the configured publication by normalized title and publication
calendar date. It keeps the record whose key matches the current export and
leaves groups without a matching export key untouched. The page previews every
planned deletion and requires an explicit, CSRF-protected confirmation.

The key migration page is available at `/atprotoexport/migrate`. It matches
legacy 16-character keys against the UUID and path of local blog posts, then
previews a create-at-new-key/delete-old-key migration using the current export
key helper. It does not change records without an exact local match, and it
requires explicit CSRF-protected confirmation. If the target key already
exists, the old key is removed only when both records contain identical data.
Changing a record key changes its AT-URI; external references to the old URI
are not redirected.

## API

The plugin communicates with the following ATProto endpoints:

| Endpoint | Purpose |
|---|---|
| `com.atproto.server.createSession` | Authentication |
| `com.atproto.repo.getRecord` | Check existing records |
| `com.atproto.repo.listRecords` | Find existing and duplicate records |
| `com.atproto.repo.applyWrites` | Create, update or delete records |

## One-time Setup

Before publishing articles, you need to create a Standard.site publication record and verify your website.

Big thanks to https://hannahshelley.neocities.org/blog/2026_05_31_ATProto for getting me started.

### 1. Log in to PDSls

Go to [pdsls.dev](https://pdsls.dev/) and log in using your ATProto account (e.g. your Bluesky or Eurosky handle).

PDSls allows you to inspect and manage records in your ATProto repository.

### 2. Create a Publication Record

In PDSls, click **Create Record**.

Set the Collection to:

`site.standard.publication`

Replace the editor content with the following JSON, filling in your own details:

```json
{
  "$type": "site.standard.publication",
  "url": "https://yourdomain.com",
  "name": "Your Publication Name",
  "description": "A short description of your publication",
  "preferences": {
    "showInDiscover": true
  }
}
```

Click **Create** to publish the record.

PDSls will generate an AT-URI for your publication, looking something like:

`at://did:plc:YOUR_REPO_ID/site.standard.publication/YOUR_PUBLICATION_ID`

Save this URI. You will need the repository ID and publication record key when configuring this plugin.

### 3. Verify Your Publication

Create a plain text file named `site.standard.publication` containing only your publication AT-URI (on a single line).

Place this file in a `.well-known` directory at the root of your website:

`https://yourdomain.com/.well-known/site.standard.publication`

The file must be publicly accessible and contain no additional text or formatting.

### 4. Add Publication Metadata

Add the following link tag to the `<head>` section of your website:

```html
<link rel="site.standard.publication"
      href="at://YOUR_REPO_ID/site.standard.publication/YOUR_PUBLICATION_ID" />
```

Replace `YOUR_REPO_ID` and `YOUR_PUBLICATION_ID` with the values from your publication AT-URI.

This allows ATProto-compatible platforms to associate your domain with your Standard.site publication.

### 5. Add Article Metadata

To make individual articles discoverable, add the following to the `<head>` section of your Kirby site:

```php
<link rel="site.standard.publication"
      href="at://YOUR_REPO_ID/site.standard.publication/YOUR_PUBLICATION_ID" />

<?php if ($page->template()->name() === 'blogpost'): ?>
<link rel="site.standard.document"
      href="at://YOUR_REPO_ID/site.standard.document/<?= mirtheAtprotoDocumentRkey((string)$page->uuid()) ?>" />
<?php endif ?>
```

The publication link should be included on every page. The document link should only be included on individual blog posts. The plugin's `mirtheAtprotoDocumentRkey()` helper derives the stable 13-character document key from the Kirby page UUID; use the same helper wherever you construct document AT-URIs. The key is syntactically accepted for the TID record-key format, but its hash-derived timestamp component does not represent the time the record was created.

Replace `YOUR_REPO_ID` and `YOUR_PUBLICATION_ID` with your own values.

## License

MIT License.

Copyright (c) Mirthe Valentijn.
