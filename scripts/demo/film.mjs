// Cuts the waits out of the raw video of a demonstration film, then writes
// film.mp4 and film.gif with ffmpeg. The GIF must stay under 10 MB, the size
// limit of an image in a GitHub README.
import { execFileSync } from 'node:child_process'
import { rmSync, statSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

export const maxGifBytes = 10 * 1024 * 1024
const frameRate = 25
// Frame rates to try for the GIF, from the best to the smallest file.
const gifFrameRates = [10, 8, 6]

// A static part of the film longer than minWait seconds is a wait. The film
// keeps keep seconds of it, half at its start and half at its end.
export function findWaits(samples, { minWait = 2, keep = 1 } = {}) {
    const waits = []
    let start = 0
    for (let index = 1; index <= samples.length; index++) {
        if (index < samples.length && samples[index].key === samples[start].key) continue
        const end = samples[index - 1].time
        if (end - samples[start].time >= minWait) {
            waits.push({ from: samples[start].time + keep / 2, to: end - keep / 2 })
        }
        start = index
    }
    return waits
}

function ffmpeg(args) {
    execFileSync('ffmpeg', ['-hide_banner', '-loglevel', 'error', '-y', ...args], { stdio: ['ignore', 'inherit', 'inherit'] })
}

function keptParts(duration, cuts) {
    const parts = []
    let from = 0
    for (const cut of [...cuts].sort((a, b) => a.from - b.from)) {
        if (cut.from > from) parts.push([from, cut.from])
        from = Math.max(from, cut.to)
    }
    if (duration > from) parts.push([from, duration])
    return parts
}

function writeGif(folder) {
    const gif = join(folder, 'film.gif')
    for (const rate of gifFrameRates) {
        ffmpeg(['-i', join(folder, 'film.mp4'), '-vf',
            `fps=${rate},split[a][b];[a]palettegen=max_colors=128:stats_mode=diff[p];` +
            '[b][p]paletteuse=dither=bayer:bayer_scale=4:diff_mode=rectangle', gif])
        const bytes = statSync(gif).size
        if (bytes < maxGifBytes) return bytes
    }
    rmSync(gif)
    throw new Error(`The GIF is over 10 MB at ${gifFrameRates.at(-1)} frames per second. Make the film shorter.`)
}

// Writes film.mp4, film.gif and cuts.txt in the folder, and returns the report lines.
export function makeFilm(raw, duration, cuts, folder) {
    const parts = keptParts(duration, cuts)
    const select = parts.map(([from, to]) => `between(t,${from.toFixed(3)},${to.toFixed(3)})`).join('+')
    ffmpeg(['-i', raw, '-an', '-vf', `fps=${frameRate},select='${select}',setpts=N/${frameRate}/TB`,
        '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-crf', '23', '-movflags', '+faststart', join(folder, 'film.mp4')])
    const bytes = writeGif(folder)
    const kept = parts.reduce((total, [from, to]) => total + to - from, 0)
    const lines = [
        `Raw film: ${duration.toFixed(1)} s, film: ${kept.toFixed(1)} s, ${cuts.length} waits cut.`,
        'Cut waits:',
        ...cuts.map((cut) => `  cut at ${cut.from.toFixed(1)} s: ${(cut.to - cut.from).toFixed(1)} s`),
    ]
    writeFileSync(join(folder, 'cuts.txt'), lines.join('\n') + '\n')
    return [...lines, `GIF: film.gif, ${bytes} bytes, under 10 MB.`]
}
