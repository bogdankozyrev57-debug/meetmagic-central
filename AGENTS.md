<!-- LOVABLE:BEGIN -->
> [!IMPORTANT]
> This project is connected to [Lovable](https://lovable.dev). Avoid rewriting
> published git history — force pushing, or rebasing/amending/squashing commits
> that are already pushed — as it rewrites history on Lovable's side and the
> user will likely lose their project history.
>
> Commits you push to the connected branch sync back to Lovable and show up in
> the editor, so keep the branch in a working state.
<!-- LOVABLE:END -->

- Database backups are built by the PHP API and stored in the private `api-php/storage/backups/` directory, reachable only through the admin-gated `/backup` route — keep the dump text MySQL-compatible so phpMyAdmin can import it without edits, because the user's workflow is opening the project's own copy instead of a hand-made file.

- Local PHP authentication stores credentials in accounts linked to profiles, with additive SQL migrations for existing databases; this avoids deleting existing event data during schema updates.
- Local PHP queries use native PDO prepares with explicitly typed parameters and server-side role refresh on every protected request; integer pagination works and revoked roles cannot persist in sessions.
- Do not execute downloaded SQL dumps in the PHP service; the legacy sync entry points are disabled to prevent bypassing prepared statements and destroying local credentials.
- Keep isolated PHP/MariaDB integration tests in api-php/tests; they must create temporary databases rather than use project credentials.

