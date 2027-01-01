import { existsSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { defineLoader, type SiteConfig } from 'vitepress'
import { repository } from '../config.mts'
import { hasHomeFeatures, installSteps, readme, siteLinks, SourceError, type Readme, type Step } from './sources.ts'

export interface Action {
    text: string
    href: string
}

export interface HomeData extends Readme {
    actions: Action[]
    steps: Step[]
    installGuide: string
}

declare const data: HomeData
export { data }

// The home page reads its texts at build time from their single sources. See "Sources of the home page" in
// CONTRIBUTING.md. The paths are relative to this file.
export default defineLoader({
    watch: ['../../../README.md', '../../../docs/guide/install.md', '../../../docs/guide/connect.md', '../../index.md'],
    load(): HomeData {
        const config: SiteConfig = (globalThis as { VITEPRESS_CONFIG?: SiteConfig }).VITEPRESS_CONFIG!
        const read = (path: string) => readFileSync(join(config.srcDir, path), 'utf8')
        const resolve = siteLinks(config.site.base, config.pages, repository)
        const sources = readme(read('README.md'), (path) => existsSync(join(config.srcDir, path)), resolve)
        const home = hasHomeFeatures(read('site/index.md'))
        if (sources.features && home) {
            throw new SourceError('site/index.md', 'remove its "features:" list, because README.md has a "## Features" section')
        }
        if (!sources.features && !home) {
            throw new SourceError('README.md', 'no "## Features" section, and site/index.md has no "features:" list')
        }
        const guide = (page: string) => {
            const path = `docs/guide/${page}.md`
            const text = read(path).match(/^# (.+)$/m)?.[1]
            if (!text) throw new SourceError(path, 'no "# " title, which gives the text of its link on the home page')
            return { text, href: resolve(path, 'README.md') }
        }
        return {
            ...sources,
            actions: [guide('install'), guide('connect')],
            steps: installSteps(read('docs/guide/install.md'), resolve),
            installGuide: resolve('docs/guide/install.md', 'README.md'),
        }
    },
})
