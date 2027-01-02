<script setup lang="ts">
import { useData, withBase } from 'vitepress'
import { computed } from 'vue'
import { data } from './home.data'

// The home page. Its texts come from their single sources (see home.data.ts), and the texts of the home page only
// come from site/index.md: the features while the README has none, the example, and the questions.

interface PageFeature {
    title: string
    details: string
    link: string
}

const { frontmatter } = useData()

// Demonstration n° 1 is the file that the README shows. The data loader stops the build when one of the two is missing.
const demonstrations = import.meta.glob<string>('../../../docs/media/demonstration-1.gif', { eager: true, query: '?url', import: 'default' })
const demonstration = Object.values(demonstrations)[0]
// Its first image, which the build makes from the film (see stillImage in config.mts), for reduced motion.
const stills = import.meta.glob<string>('../../../docs/media/demonstration-1.gif', { eager: true, query: '?still', import: 'default' })
const still = Object.values(stills)[0]

// A link of site/index.md, such as /docs/guide/use#export, to its built page.
const page = (link: string) => withBase(link.replace(/^([^#]*?)(?:\.html)?(#.*)?$/, (_, path: string, hash = '') => `${path}.html${hash}`))

const features = computed(() => data.features?.map((feature) => ({ ...feature, link: undefined, text: undefined }))
    ?? (frontmatter.value.features as PageFeature[]).map((feature) => ({ title: feature.title, html: undefined, text: feature.details, link: page(feature.link) })))

// A card of the home page: a surface, a border, and a soft shadow, which rise a little under the pointer.
// The hover variant of Tailwind CSS applies only on a screen that can hover: a touch leaves no hover state.
const card = 'tw:rounded-2xl tw:border tw:border-(--bfm-card-border) tw:bg-(--bfm-card-bg) tw:shadow-(--bfm-shadow) '
    + 'tw:motion-safe:transition-[translate,box-shadow] tw:motion-safe:duration-200 tw:motion-safe:ease-out '
    + 'tw:hover:shadow-(--bfm-shadow-lift) tw:motion-safe:hover:-translate-y-0.5'
// A button rises the same way under the pointer and with the focus of the keyboard.
const lift = 'tw:motion-safe:transition-[background-color,border-color,translate,box-shadow] tw:motion-safe:duration-200 tw:motion-safe:ease-out '
    + 'tw:hover:shadow-(--bfm-shadow-lift) tw:focus-visible:shadow-(--bfm-shadow-lift) tw:motion-safe:hover:-translate-y-0.5 tw:motion-safe:focus-visible:-translate-y-0.5'
const heading ='tw:font-(family-name:--bfm-font-family-title) tw:text-3xl tw:font-semibold tw:tracking-tight tw:text-balance tw:text-(--vp-c-text-1) tw:md:text-4xl'
const prose = 'tw:[&_a]:font-medium tw:[&_a]:text-(--vp-c-brand-1) tw:[&_a]:underline tw:[&_a]:decoration-1 tw:[&_a]:underline-offset-3 tw:[&_a:hover]:decoration-2 '
    + 'tw:[&_:not(pre)>code]:rounded tw:[&_:not(pre)>code]:bg-(--vp-code-bg) tw:[&_:not(pre)>code]:px-1.5 tw:[&_:not(pre)>code]:py-0.5 tw:[&_:not(pre)>code]:font-(family-name:--vp-font-family-mono) tw:[&_:not(pre)>code]:text-[0.875em] tw:[&_:not(pre)>code]:text-(--vp-code-color)'
const code = 'tw:rounded-xl tw:border tw:border-(--bfm-card-border) tw:bg-(--vp-c-bg) tw:px-5 tw:py-4 tw:font-(family-name:--vp-font-family-mono) tw:text-sm tw:leading-6 tw:text-(--vp-c-text-1) tw:whitespace-pre-wrap tw:wrap-anywhere'
</script>

<template>
    <div
        id="home"
        class="tw:mx-auto tw:max-w-6xl tw:px-6 tw:pb-24 tw:text-(--vp-c-text-1) tw:selection:bg-(--vp-c-brand-soft) tw:md:px-8
            tw:[&_a:focus-visible]:rounded-sm tw:[&_a:focus-visible]:outline-3 tw:[&_a:focus-visible]:outline-offset-3 tw:[&_a:focus-visible]:outline-(--bfm-focus)
            tw:[&_summary:focus-visible]:rounded-md tw:[&_summary:focus-visible]:outline-3 tw:[&_summary:focus-visible]:outline-offset-2 tw:[&_summary:focus-visible]:outline-(--bfm-focus)"
    >
        <section data-section="hero" aria-labelledby="home-title" class="tw:grid tw:items-center tw:gap-6 tw:pt-6 tw:pb-14 tw:md:grid-cols-[minmax(0,1fr)_auto] tw:md:gap-16 tw:md:pt-20 tw:md:pb-20">
            <!-- The halo: a teal light around the logo, an amber light behind the texts (see home.css). -->
            <div class="bfm-enter tw:relative tw:w-fit tw:md:order-last">
                <span aria-hidden="true" class="bfm-halo bfm-halo-teal" />
                <img :src="withBase('/logo.svg')" alt="" width="208" height="208" class="tw:relative tw:block tw:size-14 tw:rounded-[22%] tw:shadow-lg tw:shadow-(color:--vp-c-brand-soft) tw:md:size-52">
            </div>
            <div class="bfm-enter tw:relative">
                <span aria-hidden="true" class="bfm-halo bfm-halo-amber" />
                <h1 id="home-title" class="tw:relative tw:font-(family-name:--bfm-font-family-title) tw:text-4xl tw:font-bold tw:tracking-tight tw:text-balance tw:text-(--vp-c-brand-1) tw:sm:text-5xl tw:lg:text-6xl">
                    {{ data.title }}
                </h1>
                <p :class="['tw:relative tw:mt-5 tw:max-w-[64ch] tw:leading-7 tw:md:mt-6 tw:md:text-lg tw:md:leading-8 tw:text-pretty tw:text-(--vp-c-text-2)', prose]" v-html="data.hook" />
                <div class="tw:relative tw:mt-8 tw:flex tw:flex-wrap tw:gap-3">
                    <a
                        v-for="(action, index) in data.actions"
                        :key="action.href"
                        :href="action.href"
                        :class="['action tw:inline-flex tw:min-h-12 tw:items-center tw:rounded-full tw:border tw:px-6 tw:text-base tw:font-semibold', lift,
                                 index === 0
                                     ? 'tw:border-transparent tw:bg-(--vp-button-brand-bg) tw:text-(--vp-button-brand-text) tw:hover:bg-(--vp-button-brand-hover-bg) tw:focus-visible:bg-(--vp-button-brand-hover-bg)'
                                     : 'tw:border-(--vp-c-divider) tw:bg-(--vp-c-bg-soft) tw:text-(--vp-c-text-1) tw:hover:border-(--vp-c-brand-1) tw:focus-visible:border-(--vp-c-brand-1)']"
                    >{{ action.text }}</a>
                </div>
            </div>
        </section>

        <section data-section="demonstration" aria-labelledby="home-demonstration" class="tw:py-10">
            <figure v-if="data.demonstration" class="tw:m-0">
                <h2 id="home-demonstration" class="tw:sr-only">Demonstration</h2>
                <picture class="tw:block">
                    <source :srcset="still" media="(prefers-reduced-motion: reduce)">
                    <img :src="demonstration" :alt="data.demonstration.alt" class="tw:w-full tw:rounded-2xl tw:border tw:border-(--vp-c-divider) tw:shadow-xl">
                </picture>
                <figcaption v-if="data.demonstration.caption" :class="['tw:mt-4 tw:text-center tw:text-sm tw:text-(--vp-c-text-2)', prose]" v-html="data.demonstration.caption" />
            </figure>
            <div
                v-else
                :class="['tw:max-w-3xl', prose,
                         'tw:[&_h2]:font-(family-name:--bfm-font-family-title) tw:[&_h2]:text-2xl tw:[&_h2]:font-semibold tw:[&_h2]:tracking-tight tw:md:[&_h2]:text-3xl',
                         'tw:[&_p]:mt-4 tw:[&_p]:max-w-[64ch] tw:[&_p]:leading-7 tw:[&_p]:text-(--vp-c-text-2)',
                         'tw:[&_pre]:my-6 tw:[&_pre]:w-fit tw:[&_pre]:max-w-full tw:[&_pre]:rounded-3xl tw:[&_pre]:rounded-bl-md tw:[&_pre]:bg-(--vp-c-brand-soft) tw:[&_pre]:px-6 tw:[&_pre]:py-4 tw:[&_pre]:shadow-(--bfm-shadow) tw:[&_pre]:font-(family-name:--vp-font-family-base) tw:[&_pre]:text-lg tw:[&_pre]:leading-7 tw:[&_pre]:font-medium tw:[&_pre]:whitespace-pre-wrap tw:[&_pre]:text-(--vp-c-text-1) tw:[&_pre_code]:font-[inherit]']"
            >
                <slot name="example" />
            </div>
        </section>

        <section data-section="features" aria-labelledby="home-features" class="tw:py-14">
            <h2 id="home-features" :class="heading">Features</h2>
            <ul role="list" class="tw:mt-10 tw:grid tw:list-none tw:gap-6 tw:p-0 tw:sm:grid-cols-2 tw:lg:grid-cols-3">
                <li v-for="feature in features" :key="feature.title" :class="['tw:p-6', card]">
                    <h3 class="tw:font-(family-name:--bfm-font-family-title) tw:text-xl tw:font-semibold tw:tracking-tight tw:[&_a]:text-(--vp-c-text-1) tw:[&_a:hover]:text-(--vp-c-brand-1) tw:[&_a:hover]:underline tw:[&_a:hover]:underline-offset-3">
                        <a v-if="feature.link" :href="feature.link">{{ feature.title }}</a>
                        <template v-else>{{ feature.title }}</template>
                    </h3>
                    <p v-if="feature.html" :class="['tw:mt-3 tw:leading-7 tw:text-pretty tw:text-(--vp-c-text-2)', prose]" v-html="feature.html" />
                    <p v-else class="tw:mt-3 tw:leading-7 tw:text-pretty tw:text-(--vp-c-text-2)">{{ feature.text }}</p>
                </li>
            </ul>
        </section>

        <section data-section="install" aria-labelledby="home-install" class="tw:py-14">
            <h2 id="home-install" :class="heading">Install in {{ data.steps.length }} steps</h2>
            <ol role="list" class="tw:mt-10 tw:grid tw:max-w-3xl tw:list-none tw:gap-5 tw:p-0">
                <li v-for="(step, index) in data.steps" :key="index" :class="['tw:grid tw:grid-cols-[2.5rem_minmax(0,1fr)] tw:gap-x-4 tw:p-5 tw:md:p-6', card]">
                    <span aria-hidden="true" class="tw:flex tw:size-10 tw:items-center tw:justify-center tw:rounded-full tw:bg-(--vp-c-brand-soft) tw:font-semibold tw:text-(--vp-c-brand-1)">{{ index + 1 }}</span>
                    <div class="tw:min-w-0 tw:pt-1.5">
                        <p :class="['tw:leading-7', prose]" v-html="step.html" />
                        <pre v-if="step.code" :class="['tw:mt-3', code]"><code>{{ step.code }}</code></pre>
                    </div>
                </li>
            </ol>
            <p :class="['tw:mt-10 tw:font-semibold', prose]">
                <a :href="data.installGuide">Read the install guide</a>
            </p>
        </section>

        <section data-section="scores" aria-labelledby="home-scores" class="tw:py-14">
            <h2 id="home-scores" :class="heading">Quality checks</h2>
            <ul role="list" class="tw:mt-8 tw:flex tw:list-none tw:flex-wrap tw:gap-3 tw:p-0">
                <li v-for="badge in data.badges" :key="badge.image">
                    <a :href="badge.href" class="tw:group tw:flex tw:min-h-6 tw:items-center">
                        <img
                            :src="badge.image" :alt="badge.label" height="20"
                            class="tw:h-5 tw:w-auto tw:rounded-[3px] tw:shadow-(--bfm-shadow) tw:motion-safe:transition-[translate,box-shadow] tw:motion-safe:duration-200 tw:motion-safe:ease-out
                                tw:group-hover:shadow-(--bfm-shadow-lift) tw:motion-safe:group-hover:-translate-y-0.5"
                        >
                    </a>
                </li>
            </ul>
        </section>

        <section data-section="faq" aria-labelledby="home-faq" class="tw:py-14">
            <h2 id="home-faq" :class="heading">Questions</h2>
            <div
                :class="['tw:mt-8 tw:max-w-3xl tw:border-t tw:border-(--vp-c-divider)', prose,
                         'tw:[&_details]:border-b tw:[&_details]:border-(--vp-c-divider)',
                         'tw:[&_summary]:cursor-pointer tw:[&_summary]:py-5 tw:[&_summary]:text-lg tw:[&_summary]:font-semibold tw:[&_summary]:text-(--vp-c-text-1) tw:[&_summary:hover]:text-(--vp-c-brand-1)',
                         'tw:[&_p]:pb-5 tw:[&_p]:leading-7 tw:[&_p]:text-(--vp-c-text-2)']"
            >
                <slot name="faq" />
            </div>
        </section>
    </div>
</template>
