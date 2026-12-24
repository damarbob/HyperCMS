# Changelog

All notable changes to HyperCMS are listed here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [Unreleased]

## [0.1.0-alpha.12] - 2026-12-24

This release updates TinyMCE, the editor for rich text fields, from 8.0.1 to 8.12.0.

No database changes or `hyper:upgrade` run are needed.

- Update `app/`, `composer.lock`, `package.json` and `package-lock.json` together.
- Run `composer install` and `npm install`.
- Run `php spark hyper:vendor-publish tinymce --nodejs --force`, or your browsers keep loading the old editor files. A Docker install that is rebuilt and recreated publishes them itself.

### Changed

- **TinyMCE licence**: TinyMCE 8.12.0 is offered under GPL 2 or later, or under Tiny's own terms. HyperCMS uses it under the GPL (3369fe0).
- **StarCore**: Moved to the published 0.2.0 from 0.2.0-alpha.2 (ff68bbd).

### Fixed

- **Error messages**: Left table and column names readable, so a setting such as `stardust.usersTable = users` no longer turns every "users" into `[hidden]` (951c948).

### Security

- **Rich text editor**: Updated TinyMCE past three cross-site scripting advisories rated high, which were fixed by 8.5.1 (3369fe0).

## [0.1.0-alpha.11] - 2026-12-24

This release stops error answers from showing the site's settings, and updates CodeIgniter Shield, the library that handles signing in, from 1.1.0 to 1.5.0.

Every earlier 0.1.0 release exposes a site that runs in development mode, meaning `CI_ENVIRONMENT` is set to `development` (or `testing`) in `.env` or in the server's environment. Its error page lists every value in `.env`, the database password included, to whoever caused the error. On 0.1.0-alpha.10 a request to the sign-in address from someone with no account was enough to get them, as a page or as JSON. If that is your site, do the following.

- Set `CI_ENVIRONMENT = production` now, before you upgrade. This release takes the settings out of error answers, but development mode still shows file paths and code, and its debug toolbar lets any visitor read what other people sent, their passwords included.
- If others could reach the site, change the database password, the mail password, `encryption.key` and any API key in `.env`. Then have users change their passwords and replace their API access tokens.
- If you use Voltic, change its API key wherever you set it. Releases 0.1.0-alpha.5 to alpha.10 also wrote it to `writable/logs` in development mode, so delete those logs.

A site in production mode showed none of this on its error pages. A message from a failed action could still hold a setting, such as the database name, and reach a signed-in user or an API client. Those are hidden too now.

Every earlier 0.1.0 release also ships Shield 1.1.0, where the emailed sign-in link signs a person in without asking for the two-factor code. Two-factor sign-in is off unless you set a `login` action in `app/Config/Auth.php`, so a site that never did is not affected by that.

No database changes or `hyper:upgrade` run are needed. Update `app/`, `modules/`, `composer.json` and `composer.lock` together, then run `composer install`. If you changed `app/Config/Constants.php`, `app/Config/Exceptions.php` or a file in `app/Views/auth` or `app/Views/errors`, merge the changes into your copy.

This release leaves two things about two-factor as they were.

- With two-factor on, the sign-in link and the code arrive in the same mailbox, so someone who can read that mailbox can still sign in without the password. To require the password every time, set `$allowMagicLinkLogins` to `false` in `app/Config/Auth.php`. Someone with access to the server or to User Management then has to set a new password for anyone who forgets theirs.
- `api/v1/auth/login` still gives an access token for an email and password alone, with no code.

The `auth_logins` table lists sign-ins by link under the `id_type` `magic-link`, so with two-factor on, look there for any you did not expect.

### Changed

- **Shield version**: Required `codeigniter4/shield` 1.5 or newer, so no install can resolve an older one (4ad2b1e).
- **Sign-in messages**: Gave a wrong password the same message as an unknown email on the password form (4ad2b1e).
- **Account emails**: Added the username to the sign-in link, two-factor and activation emails (4ad2b1e).
- **Sign-in pages**: Escaped the messages on the sign-in, registration and sign-in link pages. Shield now puts the typed email address into one of them, which these pages printed as it was (b1b2f44).

### Security

- **Settings in error answers**:
  - Stopped stack traces from recording what each function was called with, which on 0.1.0-alpha.10 put every `.env` value into a JSON error answer (1c248be).
  - Removed the tab of the development error page that listed `$_SERVER`, the session and the constants (1c248be).
  - Replaced setting values of four characters or more with `[hidden]` in error messages sent to a browser or an API client (1c248be).
- **Voltic API key**: Stopped writing the key to the log (6a512ad).
- **Sign-in link and two-factor**: Updated `codeigniter4/shield` to 1.5.0, where the sign-in link asks for the two-factor code too (4ad2b1e).
- **Code guessing**: Updated past advisory GHSA-5j45-j4v6-34wj (rated high), about guessing the emailed two-factor and activation codes, so `composer audit` no longer reports it. Its fix is a limit of 10 requests a minute per address on the code pages, which HyperCMS already applied to everything under `auth/` in `app/Config/Filters.php` (4ad2b1e).

## [0.1.0-alpha.10] - 2026-12-24

This release closes an SQL injection that needed no sign-in on a site with a public model, uploads that let a signed-in account run its own code on the server or put script on the site, and holes in who can read and change entries. The entry screens, which every site has, and screens of the Paging System, Data Comparison and Voltic modules let signed-in accounts do things they should not. Every earlier 0.1.0 release has the SQL injection, so upgrade soon. A module's fixes concern a site only when `star.activeModules` in its `.env` names the module. It now needs PHP 8.2 or newer, so check your server first. No database changes or `hyper:upgrade` run are needed, but update `app/`, `modules/`, `public/index.php`, `public/.htaccess`, `spark`, `composer.json` and `composer.lock` together, then run `composer install`.

For the access holes, the accounts concerned are those outside the `superadmin`, `admin` and `developer` groups, such as `user` and `beta`, and staff accounts on a model whose user groups leave them out. Registration is off by default, so you have `user` accounts only if you made them or turned registration on.

A model with no user groups is still open to every signed-in account for reading. Set user groups on the models that should not be.

After upgrading, check these.

- Look in `public/uploads` and `public/.hyper-dev/uploads` for files ending in `.php`, `.phtml`, `.phar`, `.html`, `.htm`, `.xml`, `.xsl` or `.svg`, or with no ending. The upgrade leaves them where they are, so the server still runs a PHP file and a browser still runs script in the others. A file stored by an entry or the page editor ends in a number and a random code before its ending, such as `logo-1798066140_4a155b06d31f8464116a.svg`. Delete what nobody on your side meant to put there, and if a PHP file is among them, treat the server as taken over.
- If a model is public, or any account belongs to someone you do not fully trust, treat the database as possibly read. Change passwords, and replace any key or secret you keep in entries or settings. Web server logs do not usually record what was posted, so they cannot show whether this happened. SQL errors from `api/v1/model` in `writable/logs` are a sign that someone tried.
- Look in the trash and in the `deleter_id` column of the `entries` table for entries removed by an account that should not have removed them.
- Look in the `entry_data` table for rows whose `creator_id` is an account that should not have saved them. A cleared history leaves no rows to look at.
- Review the user groups of your models. Editing, saving, creating, trashing and restoring now follow them, for a `superadmin` too.
- On a site with the Paging System, make sure the selected models are the ones you chose.
- If you run Voltic, look for unexpected usage on your AI provider account.

### Added

- **Access probes**: Added probes to `tests/regression/probe.php` for the entry routes, the module screens and model user groups, each with an allowed request as the control (e49d33a, 22f9384, e28ee71, 57b98b5).
- **Search probes**: Added probes for the field search of `api/v1/model`, with and without sign-in (5f7d4cc).
- **Upload probes**: Added probes that send a PHP file through the entry save and the Paging System upload, with a plain file as the control, and then HTML, SVG and XML files (02c12e5, fead081, 0b719c4).
- **Upgrade and model checks**: Made the upgrade test compare the reported sort columns with the database, and added write flows that save a model field with no `id` or `type` (42a928a, 3854901).

### Changed

- **PHP version**: Required PHP 8.2 or newer, where 8.1 was enough before. CodeIgniter 4.7.7, which holds the framework's security fixes, does not run on 8.1.
- **Upload types**: Limited a file uploaded with an entry or from the page editor to the types in `Config\FileManager::$uploadExtensions`, which covers pictures, sound, video, documents, archives, fonts, styles and scripts. HTML, SVG and XML are no longer accepted there. Add a type to `$uploadExtensions` if your site needs another, and if you changed `app/Config/FileManager.php`, merge `$uploadExtensions` and `$uploadExtensionsKeptByName` into your copy (fb5f512, 90de707).
- **Model fields**: Refused to save a model unless its fields are a JSON list in which every field has an `id` and a `type`, and showed why. A model saved earlier without one needs it added before its next save (d08310b).

### Fixed

- **Paging System upload**: Made the upload work outside production again. Since `0.1.0-alpha.9` it answered with an error there (17e1bd5).
- **Models trash**: Kept the trashed entries of other models when the models trash is emptied. Emptying it also removed them, and left their versions behind in the `entry_data` table (23a9a23).

### Security

- **SQL injection in the model feed**: Accepted only a field id as the field to search in `api/v1/model` and in the version history of an entry. The model feed passed other text into the database query as SQL. It needed no sign-in on a model marked public, and otherwise any account that could read a model could use it. It could be used to read other data in the database, including accounts and password hashes (2163e30).
- **StarDust**: Updated `damarbob/stardust` to `0.2.0-alpha.4`, which escapes field names, search values and model field ids before they reach SQL. Until then a `superadmin` could put SQL into a model field id, which ran when the sort columns were built. A queued index job that the database refuses, as MySQL does, now fails where it used to pass, and `api/v1/models` answers also carry `current_model_data_id`.
- **HTML parser**: Updated `masterminds/html5` to 2.12.0. The old version split a quoted attribute value at a form feed character, so escaped text could become a new attribute such as `onfocus`, and every admin screen goes through this parser (2ff8ff5).
- **CodeIgniter**: Updated `codeigniter4/framework` from 4.6.0 to 4.7.7, which fixes security advisories reported against 4.6.0. They include session forgery without signing in through the file session handler, which HyperCMS uses unless you changed it (GHSA-364h-j8x6-x34x), and SQL injection through bind placeholders (GHSA-fwrw-3m6c-cwjh). The update also changes files in `app/Config` and adds `Hostnames.php` and `WorkerMode.php` there, so if you changed any of them, merge the new settings into your copy.
- **Uploads that run as code**: Refused runnable file names in entry saves and in the Paging System upload, with the rule File Manager already uses. A `superadmin`, `admin` or `developer` account could upload a PHP file with an entry, and any account outside the `user` group could do it through the Paging System upload. The server then ran it for anyone who asked for it (8605696).
- **Uploads that run in the browser**: Refused HTML, SVG and XML files in the same two uploads. The same accounts could upload one, also under the name of a picture, and its script then ran as part of the site for anyone who opened it, a signed-in `superadmin` included. File Manager still takes these types, since it manages the files of a site, so give it only to accounts you trust with that (fb5f512).
- **Uploads of unknown content**: Refused an upload in the same two places when PHP cannot tell what its content is, unless its type is one whose real files often look that way, such as scripts, Markdown, fonts and archives. Before, the ending the sender typed was kept for any type (90de707).
- **Content type guessing**: Sent `X-Content-Type-Options: nosniff` for static files through `public/.htaccess` and from the File Manager file view, so a browser keeps to the type the server names and does not read a file as a page. The `.htaccess` rule needs Apache with `mod_headers`, which the Docker image now enables, so rebuild that image. nginx and `spark serve` ignore `.htaccess`, so on nginx add `add_header X-Content-Type-Options nosniff;` to your server settings (498f85f).
- **User list**: Checked the sort column of the User Management list. A `superadmin` request could put SQL into its query on a database without the `ONLY_FULL_GROUP_BY` mode, which MariaDB leaves off by default (65c8a22).
- **Entry edit form**: Checked the model of the entry being opened. Any signed-in account could open the edit form of any entry, including one in a model limited to developers (e28e86f).
- **Writing entries**: Checked the model of every entry before saving, creating, trashing or restoring it. An `admin` account could overwrite, create, trash or restore entries in a model limited to developers (e28e86f).
- **Trashing entries**: Limited trashing from a model's list to the `superadmin`, `admin` and `developer` groups. A `user` account could trash entries (250d7c6).
- **Clearing history**: Limited clearing an entry's history to the same three groups, and clearing a model's history to `superadmin`. A `user` account could do both on a model open to it (250d7c6).
- **Trashed entries and models**: Applied model user groups to trashed entries and models. An `admin` account could clear the history of a developer-only entry that was in the trash (a93261f).
- **Public models**: Kept the history and trash of a public model behind its user groups. A signed-in account outside them could read both (886b8c1).
- **Data Comparison**: Limited `admin/data-comparison` and its settings to the `superadmin`, `admin` and `developer` groups. A `user` account could overwrite any entry there (64e7b10).
- **Voltic**: Limited the chat to the same three groups and hid its menu item from everyone else. A `user` account could open it and ask about the site's entries, which Voltic sends to the AI service (6b6a0a9).
- **Page editor**: Limited `admin/editor` to the same three groups. It showed any entry by its id to every signed-in account (7088bf8).
- **Paging System settings**: Limited `admin/settings/paging-system` to `superadmin` and `developer`, the groups that see it in the menu. Any signed-in account could change which models the site reads and create the page models. An `admin` account that opened the screen by its address can no longer do so (e6e7426).
- **New page entries**: Made `admin/ps/entries/{id}/new` check the groups of the model. Its filter read the wrong part of the address, so any signed-in account could create an entry in a restricted model. The route now also needs `superadmin`, `admin` or `developer` (74a70c1).
- **Model groups in Voltic**: Stopped the chat from showing or creating an entry in a model the account may not open, and left those entries out of what it sends to the AI service (c0abb8b).
- **Model groups in the editor and Data Comparison**: Made the page editor refuse to open an entry of such a model, and Data Comparison refuse to save one (de813a2, 559a8b3).

## [0.1.0-alpha.9] - 2026-12-23

This release closes three security holes that have been open since 0.1.0-alpha.5. It needs no database changes and no upgrade steps.

If a site ran an earlier release on the public internet, search its web server access log for `2e656e76`, which is the hex of `.env`, and rotate the database password, `encryption.key` and any API key in that `.env`. Do this whatever the log shows, because the hole was open for a long time.

### Added

- **File access probes**: Added probes to `tests/regression/probe.php` for the public file route, uploads, renames, `create-file`, `bulk-action`, `delete-files`, `extract` and the history pages (c54b0eb).

### Changed

- **File manager root**: Used `fileManager.productionPath` as the root in every environment, created it when missing, and fell back to `public/` when it points at the project folder or above it. `fileManager.nonProductionPath` is no longer read (d43be11).
- **Refused file names**: Refused dot files, names that end in a dot or space, and the extensions `php`, `phtml`, `phar`, `pht`, `php3` to `php8`, `phps`, `shtml`, `cgi`, `htaccess` and `htpasswd` anywhere after the first part of a name. Files already uploaded under such names are no longer served (aa24229, cf4c7be).
- **Archives**: Checked every entry of a ZIP file before extracting it, and refused the whole archive when one entry has an unsafe name or leaves the folder (d43be11).

### Security

- **Public file route**: Served files for `/public/file-server/serve/{path}` only from the public folder. The route needs no login and used to read from the project folder too, so the hex of `.env` returned the file with the database password (cf4c7be).
- **Uploads that run as code**: Checked the file name on upload, rename, create file, save file, paste, bulk copy and move, and extract, so a `.php` file can no longer be put into the web root (d43be11).
- **File manager paths**: Resolved every path against the root, which refuses `../` in the source and destination of rename, paste, bulk actions, compress, extract and delete. These could copy, move or delete files outside the root (d43be11).
- **History pages**: Applied the per-model group check to `admin/model-data/{id}`, `admin/entry-data/{id}` and both `clear-history` actions. An account in the `user` group could open the history of a model open to developers only (500e845).
- **Folder prefix check**: Stopped `validate_directory` from accepting a sibling folder such as `public_old` as a child of `public` (aa24229).

## [0.1.0-alpha.8] - 2026-11-19

This release hardens `hyper:upgrade` and fixes two issues in the API. The upgrade steps are the same as for 0.1.0-alpha.7. The upgrade test and the stress test both pass on MariaDB 10.4.32.

### Added

- **Upgrade warning**: Listed the entry versions that name one field id more than once after `hyper:upgrade`, because the new format keeps only the last value (a3c028b).
- **Upgrade stress test**: Added `check.ps1 -Stress`, which upgrades a reconstructed 0.1 database of 12000 entries and 36000 versions with large bodies, emoji and odd field lists (191ab16).

### Security

- **Development token route**: Limited `admin/access-token/generate` to the scopes the calling token already has, because a login token could mint one with every scope. The route exists only outside production (09eb277).

### Fixed

- **Model endpoint**: Answered a logged-in `POST /api/v1/model` without an `id` with a 400, where it ended in a 500 and a critical log entry (dbfb1e0).
- **Upgrade memory**: Read at most 8 MB of entry text at a time in `hyper:upgrade`, because a run of 1 MB bodies exhausted the 128 MB limit PHP has in Docker (a1af075).
- **Upgrade emoji**: Kept emoji in entry fields when `hyper:upgrade` converts them on a three byte `utf8` database, where each one became a question mark (05374b8).

## [0.1.0-alpha.7] - 2026-11-19

This release moves the data layer from code inside the app to the `damarbob/stardust` package, and it closes the API endpoints that anyone could call without logging in. A 0.1 database needs `php spark hyper:upgrade` before it runs on this version.

### Added

- **StarDust package**: Replaced the data layer inside the app with `damarbob/stardust` at `^0.2.0-alpha.2`.
- **Upgrade command**:
  - Added `php spark hyper:upgrade [--dry-run] [--yes]` to bring a 0.1 database onto the package tables (05daea3).
  - Documented the steps in the README under "Upgrading from 0.1".
- **Token API**:
  - Added `POST /api/v1/auth/login`, which returns an access token (328c1df).
  - Added read-only `GET /api/v1/entries-resource` and `GET /api/v1/entries-resource/{id}` (3215a6f, 3cf75db).
  - Limited the entries endpoints to the `superadmin`, `admin` and `developer` groups (7badc56).
- **Public models**: Added a public switch on the model form, so a model marked public stays readable on `/api/v1/model` without a login (4a06eca).
- **Regression captures**: Added `tests/regression/` with saved API and admin responses, a seed database and `check.ps1` to compare a running copy against them (3cbeaa0).

### Changed

- **Open endpoints**:
  - Required a login session or an access token on `/api/v1/models`, `/api/v1/model`, `/api/v1/model-data`, `/api/v1/entry-data`, `/api/v1/entries` and the Data Comparison data routes. Callers that used these without a login now get a 401 (a82a215).
  - Kept `/api/v1/model` open for models marked public.
- **Model user groups**: Applied each model's user groups across the entries API, and limited `model-data` to superadmins (3631dfa).
- **Access tokens**:
  - Expired login tokens after 30 days and added `expires_at` to the login response (beb4801).
  - Refused every access token that has no expiry date (417d801).
- **Data access**: Moved every controller, filter and module onto the new `ModelStore` and `EntryStore` classes in `app/Data/`, and moved `SyntaxProcessor` to `App\Libraries\SyntaxProcessor`.

### Fixed

- **Model versions list**: Fixed the 500 error when `model-data` was called without a sort column (4cf44e3).
- **Case-sensitive systems**: Loaded the StarDust models by full class name, which fixes the crash on a fresh Linux install reported in GitHub issue 3 (690d6c5).
- **Removed properties**: Served the old `BaseController` model properties on demand, so modules that still read them keep working (d853ce5).
- **Docker entrypoint**: Waited for the database before running setup and fixed the owner of `writable/logs` (ecb8659).
- **Line endings**: Kept shell scripts on LF line endings with `.gitattributes`, so `.docker/entrypoint.sh` still runs after a clone on Windows.

### Security

- **Sort and find injection**: Accepted only plain column names in the sort parameter, escaped the sort field in the model and entry data endpoints, and escaped the `find` filter (7ccd238, 7e2637d, df8631c).
