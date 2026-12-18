# silverstripe-tracked-content

Configure pages, Elemental blocks, DataObjects and taxonomies from JSON or YAML files committed with the code, alongside content that is edited in the CMS as normal.

- You list your content folders (**collections**) in config. Each folder becomes pages or records of a class, optionally under a **holder** page.
- A file sets a record's fields and relations and, for pages or any record with an Elemental area, its **blocks**.
- Everything is **created and updated on `dev/build`** (every deploy runs it), or with `sake tasks:tracked-content-sync`.
- What a file sets is **read-only in the CMS**, with a notice that names the file. Existing records are **adopted** on the first sync, not duplicated.
- Assets are **only committed files**, beside the file that uses them or in a shared folder, imported into a read-only media folder.
- **Form submissions are never deleted by a sync.**

It replaces `silverstripe-elemental-json` and `silverstripe-dataobject-json`.

## Install

```sh
composer config repositories.tracked-content vcs https://github.com/brad-tipper/silverstripe-tracked-content
composer require bradtipper/silverstripe-tracked-content:^0.1
```

## Collections (required)

Nothing syncs until the project lists its folders:

```yaml
BradTipper\TrackedContent\TrackedContent:
  collections:
    pages:                                  # app/content/pages -> /
      dir: pages
    work:                                   # app/content/work -> /work/<name>, WorkItem pages
      class: App\Pages\WorkItem
      holder: work
      taxonomies:
        Categories: Category
      on_missing: delete
    case-studies:                           # records that are not pages
      class: App\Models\CaseStudy
      holder: work
      holder_relation: Holder
      match: Title
```

| Key | Default | |
| --- | --- | --- |
| `dir` | the collection name | folder under `content_dir` (not `assets` or `taxonomies`) |
| `class` | `page_class` | class of the records; a file may set its own `class:` |
| `holder` | none | slug of the holder page: pages hang off it, and other records point at it |
| `holder_relation` | | records that are not pages: the `has_one` that points at the holder |
| `match` | | records that are not pages: field used to adopt an existing record on the first sync |
| `taxonomies` | | `relation: Root term` pairs, see Taxonomies |
| `on_missing` | `release` | file removed: `release` (keep the record, unlock it) or `delete` |

A collection folder that does not exist is skipped, so a typo is never read as "delete everything". Page collections create missing parent pages.

## Layout

```text
app/content/
  pages/
    index.yml            -> /            (slug "home")
    about.yml            -> /about
    about/
      portrait.jpg       referenced from about.yml as @portrait.jpg
      team.yml           -> /about/team
  work/
    venture-build.yml    -> /work/venture-build (holder: work)
    venture-build/
      cover.jpg          referenced as @cover.jpg
  taxonomies/
    category.yml
  assets/                any structure you like, for shared files
    icons/arrow.svg      referenced from any file as @icons/arrow.svg
```

`.json`, `.yml` and `.yaml` all work, with the same schema.

## A file

```yaml
# app/content/pages/help/billing.yml
title: Billing help            # fields: snake_case, camelCase or the field name
meta_description: How trials and renewals work.
show_in_menus: true
slug: help/billing             # optional, pages only; defaults to the path below the collection's holder
class: Page                    # optional; defaults to the collection's class
work_date: 2022-05-04          # any db field of the class
cover: '@cover.jpg'            # has_one to a file
categories: [Branding, Web]    # many_many: names (a taxonomy term, a record's file key, or a unique Name or Title)
client: acme                   # has_one: a name
images:                        # has_many: child records, matched by `name` if they have one, else by position
  - {caption: One, image: '@one.jpg'}
blocks:                        # Elemental blocks, for any record with an Elemental area
  - id: hero                   # required, unique in the file: how re-syncs find (and update in place) this block
    type: hero                 # class name, configured alias, or derived alias (HeroBlock => hero)
    title: Billing, sorted
    media: '@billing.png'
    buttons:
      - {text: Start trial, url: /signup, variant: primary}
```

- A file with `blocks:` owns the record's whole block area, and the block editor is hidden. Leave `blocks:` out to leave the blocks alone.
- Anything that is not a field or relation is an error that names the file and path.
- References to other records are applied after every record is written, so records may point at each other.
- A file does not need `create: true`: a missing page is created, and the old key is accepted and ignored.

### Blocks on records that are not pages

Any DataObject with `ElementalAreasExtension` takes `blocks:` the same way:

```yaml
# app/content/case-studies/acme.yml
title: Acme rebrand
blocks:
  - {id: intro, type: content, html: '<p>The brief.</p>'}
```

## Forms (Elemental UserForms)

With `dnadesign/silverstripe-elemental-userforms` a form block can be configured too. **List `fields` before `email_recipients`.**

```yaml
  - id: contact
    type: form
    title: Contact us
    submit_button_text: Send
    on_complete_message: Thanks, we will reply soon.
    fields:
      - {type: text, name: name, title: Name, required: true}
      - {type: email, name: email, title: Email, required: true}
      - {type: dropdown, name: topic, title: Topic, options: [{title: General, value: general}, {title: Bug, value: bug}]}
      - {type: text, name: message, title: Message, rows: 5}
    email_recipients:
      - {email_address: support@example.com, email_subject: New enquiry, email_from: no-reply@example.com}
      - {send_email_to_field: email, email_subject: We got your message, email_from: support@example.com}   # copy to the submitter
```

Submissions are protected:

- Fields are matched by `name`, never recreated when unchanged, so their identity (and conditional logic) is stable. A submission stores its own copy of each name, title and value, so removing or renaming a field later does not change old submissions.
- `Submissions` can not be set from a file.
- A sync **refuses to remove or change the type of a block that has submissions**. That page fails with an error, nothing about it changes, and other pages still sync. Keep the block in the file, or export and delete the submissions in the CMS first.
- The block editor is hidden on managed pages, so the page gets a **Form submissions** tab (view, CSV export, delete) listing the submissions of every form block on it.

## Assets

Only committed files, referenced as `@path`:

- the path is looked up in the folder named after the file first (`about.yml` -> `about/`), then in `content_dir/assets`. A ref that matches both is an error;
- they are imported into the media library under `asset_folder` (`Managed/pages/about/portrait.jpg`, `Managed/icons/arrow.svg`), published, and **read-only** in the CMS while the committed file exists;
- a file is matched by its path and only replaced when its content changes, so re-syncs never duplicate;
- once a file is removed from the repository, its imported copy stays and can be deleted in the CMS;
- a missing file, or a path outside those folders, is an error.

## Rich text (HTML fields)

`HTMLText` and `HTMLVarchar` fields take HTML. Write it with portable references; the sync turns them into the same shortcodes the CMS editor writes, so images, file tracking and links work as usual:

```yaml
    content: |-
      <h2>Your dashboard</h2>
      <p><img src="@dashboard.png" alt="The dashboard" width="600"></p>
      <p><a href="@help/guide.pdf">Download the guide</a> or read about <a href="page:help/billing#refunds">refunds</a>.</p>
```

| You write | Stored as |
| --- | --- |
| `<img src="@path">` | `[image src="..." id="..." width="..." height="..." ...]` |
| `<a href="@path">` | `<a href="[file_link,id=...]">` |
| `<a href="page:slug#anchor">` | `<a href="[sitetree_link,id=...]#anchor">` |

- `alt`, `class`, `title` and other attributes are kept. Give one of `width` or `height` and the other follows the image's shape; give neither to use its own size. Without a `class`, the editor's default is used.
- `page:` takes a full slug (`page:home` for the home page). It may point at a page another file creates. A link to a page that does not exist is an error.
- Ordinary URLs are left alone. Don't write shortcodes with IDs by hand: IDs differ between environments.
- The HTML is otherwise stored as written. The CMS editor's tag clean-up does not run on it, and Markdown is not supported.
- The export converts shortcodes back to these references.

## Taxonomies

With `silverstripe/taxonomy`:

```yaml
# app/content/taxonomies/category.yml
name: Category
terms:
  - Branding
  - {name: Print, children: [Posters, Packaging]}
```

Terms are matched by name under their parent. A term the sync created is deleted when it leaves the file; terms added in the CMS are left alone. Refer to a term by name under the relation's configured root, by path (`Category/Print`), or by a name that is unique.

## What happens in the CMS

On a record that has a file, a notice names the file and every field the file sets is read-only; the rest stay editable. A page whose file lists `blocks:` also loses its block editor and gets a **Form submissions** tab with the submissions of its form blocks. Records that are not pages cannot be deleted while their file exists. If the file is deleted the record is released (or deleted, with `on_missing: delete`) and, if released, becomes editable again.

Pages get this automatically. For other classes:

```yaml
App\Models\CaseStudy:
  extensions:
    - BradTipper\TrackedContent\Extensions\ManagedRecordExtension
```

Add the class's own fields in `beforeUpdateCMSFields()` so the extension sees them.

## Running it

```bash
sake db:build                                  # syncs after the build (errors throw in dev, are logged in live)
sake tasks:tracked-content-sync --dry-run
sake tasks:tracked-content-sync --collection=work --force
sake tasks:tracked-content-sync --page=help/billing
sake tasks:tracked-content-export              # write an existing CMS site out as page files (and copy its images)
```

An invalid file in live is logged and that record keeps its current content, so a typo cannot break a deploy.

## Settings

| Key | Default | |
| --- | --- | --- |
| `collections` | `{}` | see above |
| `content_dir` | `app/content` | folder holding the collection folders, `taxonomies/` and `assets/` |
| `asset_folder` | `Managed` | media library folder for imported assets |
| `page_class` | `Page` | class for pages whose collection and file do not name one |
| `publish` | `true` | publish records (and blocks) after syncing, if already published or new |
| `types` | `{}` | extra block aliases, `alias: Class` |

## Moving from elemental-json and dataobject-json

```sh
composer remove bradtipper/silverstripe-elemental-json bradtipper/silverstripe-dataobject-json
composer require bradtipper/silverstripe-tracked-content:^0.1
```

Rename the config class (`BradTipper\ElementalJson\ElementalJson` or `BradTipper\DataObjectJson\DataObjectJson` to `BradTipper\TrackedContent\TrackedContent`) and merge the two `collections` lists. The first sync adopts each existing page by its URL, updates blocks in place, and leaves form submissions alone. Drop `ManagedRecordExtension` from page classes (pages get it automatically). The old `ManagedSource` and `ManagedHash` columns on pages and the `DataObjectJson_RecordState` table are left behind unused.
