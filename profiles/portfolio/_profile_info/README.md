# Frame Current

Install **Portfolio** on a new Quanta site with English enabled. From the Quanta root, use your site hostname in place of `studio.test`.

```sh
./doctor studio.test setup --profile=portfolio
./doctor studio.test check
```

Open `/en/home/`. Work, About, Services, Partners, Journal and Contact are separate pages. Replace the sample studio details and contact address before publishing.

## Editing

Sign in with the footer link. **Edit page** changes the current page. The home title is the wordmark and its teaser is the headline. **Site colors** selects one of three palettes. Adjust the font and color variables in `assets/css/screening.css` for finer control.

**New project** creates a child of Work. Add a title, teaser and project description, then use **Project media** to select files. Set the status to **Published** to include a project in Work. The newest published project also appears on Home. Open an existing project and choose **Manage project media** to update it. **New post** adds an entry to the journal.

- Use a short H.264 MP4 and a JPG, PNG or WebP poster. A still image alone is also a complete project. The last available file of each type in the saved order is used. Remove an unwanted file through the media panel.
- Choose an English WebVTT track saved as a plain UTF-8 `.txt` file with the same base name, for example `river.mp4` and `river.txt`. Quanta accepts text uploads. The profile pairs files even when the uploader adds different timestamps. Tracks must start with `WEBVTT` and fit in 64 KiB.
- Include a visual description in the project body. The starter film is silent. It includes timed English descriptions, a still poster and a download link. Controls are native, with no autoplay or third-party player.
- The media panel allows 24 MiB per file. PHP and web server limits still apply. Wait for uploads to finish before saving. The Work index only requests posters.

## Test

Run `php tests/portfolio_media_test.php` with Quanta's PHP dependencies installed. The test uses a disposable site, runs Doctor's profile selection with a PHP copy step, renders public pages and admin tools, then exercises project and palette saves. Fixture media is staged directly in the session upload directory.
