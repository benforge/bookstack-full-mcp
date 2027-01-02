// https://github.com/badges/shields/tree/master/badge-maker#as-a-library
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { makeBadge } from 'badge-maker'

const badges = JSON.parse(readFileSync('badges.json', 'utf8'))
mkdirSync('badges')
for (const [name, badge] of Object.entries(badges)) {
  const [label, message, color] = badge ?? []
  const svg = badge
    ? makeBadge({ label, message, color })
    : '<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0"/>'
  writeFileSync(`badges/${name}.svg`, svg)
}
