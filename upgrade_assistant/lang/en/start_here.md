# Start here

This package maps everything that was added to or changed in your Zen Cart {{from}} store. It is ready for an AI assistant or a developer to carry your store to the current Zen Cart.

## Using an AI

1. Use a paid plan from a major AI lab, one that can work with files and code.
2. Start a new chat or project and upload this whole zip.{{split_note}}
3. Copy the text in the box below and paste it as your first message.
4. The AI will ask you questions as it goes. Answer in your own words. If you are not sure, say so.

Never paste a password or a payment key into the chat.

```text
{{prompt}}
```

## Using a developer

Send them this zip. STORE_MAP.md is the summary, and the folders below hold the files.

## What is inside

| Item | What it is |
|---|---|
| STORE_MAP.md | The summary: features, edited Zen Cart files, database findings |
| store-map.json | The same, for tools |
| features/ | Each custom feature's files, laid out like your store |{{not_used_row}}
| details/ | What was left out, masked.md (every place a value was replaced with ****), and diagnostic.txt: counts only, safe to share with the tool's makers if something looks wrong |
| core-edits/ | Each edited Zen Cart file beside its .ORIGINAL |
| database/ | Extra tables, columns, settings and admin pages |
| reference/ | Zen Cart's sample configure files, so settings can be checked without your passwords |

Made by Upgrade Assistant for Zen Cart {{app_version}} on {{date}}: {{repo}}. If a newer version is out, running it again may give a better map.
