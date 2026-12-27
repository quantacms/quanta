# Last Tram / Dernier tram

Install **Blog** on a new Quanta site with the project's PHP dependencies in place. Replace `journal.test` with your site host.

```sh
./doctor journal.test setup --profile=blog
./doctor journal.test check
```

Open `/en/home/` or `/fr/home/`. Each edition includes an introduction, an archive and three illustrated posts. The profile uses local SVG artwork, system fonts and the standard Quanta editor.

## Publish a story

1. Use **Login** in the footer. Choose the language you want to write in and click **New post**. Write the title and body. An optional teaser appears on the home page and above the article.
2. Add an optional cover in **Manage files**. A selected thumbnail takes priority over the first available image. A text-only article works too. Describe important details in the body as the cover is decorative. Both languages share a node's file directory, so keep files used by either edition.
3. Choose **Draft** or **Published** under **Manage status** and save. Editors can return to unfinished work under **Unpublished stories** in that edition's archive. Use **Edit page** to change a story, including the **Publication date** in UTC. The date controls sorting and grouping. It does not schedule publication.
4. Use **Edit French** or **Edit English** on the original to save a second version under the same URL slug. Publish each language independently. The language link appears when the other version is published and public. For an example, compare `/en/river/` and `/fr/river/`.

The newest public story leads the home page, followed by up to four more. The archive at `/en/blog/` or `/fr/blog/` links to every published story in that language and groups them by month. To replace the masthead, edit the home page title and teaser in each edition. The home body appears beside the archive link. Customise colours and fonts in `assets/css/tram.css`.

## Check the profile

From Quanta's root run `php tests/blog_profile_test.php`. The test installs the profile into a disposable site using Doctor's setup hooks with a PHP copy step. It renders both editions, checks access and editor controls, and saves posts, covers and translations. The image fixture is staged in Quanta's session upload directory.
