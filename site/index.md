---
layout: page
title: BookStack Full MCP
titleTemplate: false

# The features of the home page, while README.md has no "## Features" section. See "Sources of the home page" in
# CONTRIBUTING.md: when the features go into the README, remove this list.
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

<script setup>
import HomePage from './.vitepress/theme/HomePage.vue'
</script>

<HomePage>
<template #example>

<h2>Ask in your own words</h2>

When your client is connected, ask it for what you need:

<pre><code>Search BookStack for pages about backups.</code></pre>

The client searches with your account. It finds only the pages that you can see in BookStack.
See [how to use BookStack from your client](/docs/guide/use).

</template>
<template #faq>

<details>
<summary>Is BookStack Full MCP an official BookStack project?</summary>

No. The BookStack project does not make or support this module. For help with it, [report a problem](/docs/guide/index#report-a-problem) to this project.

</details>

<details>
<summary>Why is there no hosted service?</summary>

The module runs inside your BookStack: you [install it on your BookStack server](/docs/guide/install). Your client connects to the MCP address of your BookStack, and you [sign in with your BookStack account](/docs/guide/connect#sign-in). No server of this project is between your client and your content.

</details>

<details>
<summary>How does AI write this project?</summary>

AI coding agents write the code, the tests, and the documentation. [How this project is made](https://github.com/benforge/bookstack-full-mcp#how-this-project-is-made) tells how each change is reviewed and tested, and [AGENTS.md](https://github.com/benforge/bookstack-full-mcp/blob/main/AGENTS.md) gives the rules that the agents follow.

</details>

<details>
<summary>What data leaves the server?</summary>

The module sends BookStack content only to the client that you connect, when it asks for it, and only the content that your account can see. Your client and the AI service that it uses receive this content. The module makes one other request: it [downloads the metadata document](/docs/guide/install#allow-a-client) of a client that the administrator allows, with [one HTTPS request](https://github.com/benforge/bookstack-full-mcp/blob/main/src/OAuth/MetadataFetch.php).

</details>

</template>
</HomePage>
