# PHP checks before push

From a trusted Quanta development checkout with the Composer dev dependencies
installed, confirm `git config --get core.hooksPath` reports `.githooks`.
The existing Composer post-install script sets this. If you skipped scripts,
you can opt in for this clone with `git config --local core.hooksPath .githooks`
after checking for an existing hooks configuration.

Run `composer test:pre-push` for an isolated local Git test. It needs PHP CLI,
Git and a POSIX shell. The push destination is a temporary bare repository.

The hook compares each outgoing **branch tip** with its destination tip. It
uses committed PHP and INC blobs, including Quanta's hook and template files.
The working tree may contain edits to those files. They do not affect the
result. Tests, dependencies, symlinks, tags and deletions are skipped. A
nested site can use the same hook directory and Quanta's tools.

- New files, including rename destinations, must pass the project rules.
- For a modified file, an existing PHPCS error can carry over only once per
  matching occurrence in the old blob. Its rule, message, column and full
  source line must match. Adding a second copy fails. Changing that line
  can require fixing its old style errors too.
- On the first push of a branch, the hook compares with the merge base of
  the destination's tracked HEAD, master or main. Fetch first to keep that
  reference current. Without a common base it checks the entire tip. If the
  destination reports an unknown old commit, fetch and retry.
- Missing tools, syntax errors and failed checks return a nonzero exit code.
  Run `vendor/bin/phpcs --standard=.phpcs.xml` for the full source report,
  including pre-existing errors.

This is a local guard on the final tree of each branch. Intermediate commits
and server-side enforcement are outside its scope.
