const palettes = ['#ff9a69', '#a9c5ff', '#d9ed82', '#f0b5c8']

export function eventArtworkVariant(sourceId: string) {
    let hash = 2_166_136_261

    for (const character of sourceId) {
        hash = Math.imul(hash ^ character.codePointAt(0)!, 16_777_619) >>> 0
    }
    return {
        color: palettes[hash % palettes.length]!,
        pattern: Math.floor(hash / palettes.length) % 3,
    }
}
