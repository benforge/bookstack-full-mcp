---
layout: home
title: BookStack Full MCP
titleTemplate: false

hero:
  name: BookStack Full MCP
  text: Your BookStack library in your AI client
  tagline: A BookStack module for teams that write their documentation in BookStack. Claude Code, Codex, and other MCP clients find, read, change, and export your content with your own BookStack account.
  image:
    src: /logo.svg
    alt: ''
  actions:
    - theme: brand
      text: Install the module
      link: /docs/guide/install
    - theme: alt
      text: Connect a client
      link: /docs/guide/connect

features:
  - title: Find and read
    details: Search all of BookStack or one book or chapter, then read the pages that you need. Read the details of your BookStack instance and its API documentation.
    link: /docs/guide/use#find-and-read
  - title: Write and organize
    details: Create, change, and delete pages, chapters, books, shelves, and comments. Move pages and chapters, set tags and cover images, attach files and links to pages, and manage the image gallery of pages. Review and restore page revisions, restore or purge recycle bin items, and change content permissions.
    link: /docs/guide/use#create-and-modify
  - title: Export and import content
    details: Get pages, chapters, and books as HTML, PDF, plain text, Markdown, or ZIP. Add a book, chapter, or page from a portable ZIP export.
    link: /docs/guide/use#export
  - title: Administer BookStack
    details: "Read the audit log, and manage accounts and roles: list, read, create, change, and delete them. These actions need administrative access that you approve, and BookStack still checks your permissions. To choose an owner or a role for content permissions, write access can list account and role names, if your BookStack permissions allow it."
    link: /docs/guide/use#manage-accounts
  - title: Choose the tools
    details: As an administrator, turn off the tool families that your users do not need.
    link: /docs/guide/install#turn-off-tool-families
  - title: Keep your permissions
    details: Each call uses the BookStack account that signs in, with its roles and permissions. You approve the access that the client asks for.
    link: /docs/guide/connect
---

## Ask in your own words

When your client is connected, ask it for what you need:

```text
Search BookStack for pages about backups.
```

The client searches with your account. It finds only the pages that you can see in BookStack.
See [how to use BookStack from your client](/docs/guide/use).
