> Delete this file once the changelog exists and has been reviewed.

# Add a changelog

- **Why**: releases are tagged, but nothing says what changed in each one.
- **Where**: new `CHANGELOG.md` in the repo root, plus a link to it from `README.md`.
- **Format**: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), newest version first, with `Added`, `Changed`, `Fixed` and `Removed` headings as needed. Version headings match the tags without the `v`.
- **First entry**: `1.1.0`, dated the day it is tagged. Write it for users of the app, from the commits since `v1.0.7`:
  - Added: per-user time zones, email and push alert settings with one-click unsubscribe, email confirmation for new accounts, a switch to close signups, editable watched dates, database backup and restore scripts, TMDB credit.
  - Changed: alerts go out once a day from 8am in the user's own time zone, grouped into one email, and missed ones are caught up for up to 3 days. The dashboard lists recently watched shows first. History can be browsed in full instead of stopping at 200 entries.
  - Fixed: air dates, watch dates and streaks use the user's own day. Streaks and yearly counts may shift slightly for existing users.
- **Older versions**: leave them out. Say in one line that earlier releases are only in the git tags.
- **After that**: add the entry for each new version in the last commit before its tag.
- **Door**: two-way.
- **Verify**: the top version matches the newest tag, and the README link opens.
