# Inline file editing

Place an EDIT link beside a file in a node template. Replace `home` with the target node name. Each link opens a single Shadow panel with the usual Save and Cancel actions.

```text
[EDIT|widget=single|components=inline_file_form,node_form|file_field=thumbnail|title=Replace cover:home]
[EDIT|widget=single|components=inline_file_form,node_form|file_field=avatar|title=Replace avatar:home]
[EDIT|widget=single|components=inline_file_form,node_form|file_field=gallery|title=Manage gallery:home]
```

- The user needs edit access to the target node.
- `thumbnail` and `avatar` store one filename each. The previous file stays available until the server accepts a replacement. Saving changes the reference and leaves the original file on disk for other uses.
- `gallery` stores an ordered list. Drag the handles to change the order, including newly uploaded rows. Use `files` for the node's general file list.
- Save waits for all uploads to finish. A rejected upload can be retried without clearing the previous entry. Saving closes the panel without redirecting.

## Regression checks

From the repository root with Quanta's PHP dependencies installed and Node 22 available, run

```sh
php tests/inline_files_test.php
npm install --no-save --package-lock=false --ignore-scripts jsdom@26.1.0
node --test tests/inline_files.test.cjs
```

The PHP test creates a disposable site and puts fixture files directly in a session's staging area. The JS tests use the shipped upload callbacks and Shadow serializer with simulated network responses.
