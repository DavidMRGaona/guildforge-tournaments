import { describe, expect, it } from 'vitest';

/**
 * A class that draws its own ring on focus takes the browser's outline away, or the field shows two
 * borders at once (#229). The outline goes only where a ring replaces it: the focus always shows.
 * `outline-hidden` is the one to use: with forced colours the browser drops the ring, a shadow, and
 * that one still draws an outline, which `outline-none` does not.
 */
const SOURCES = import.meta.glob<string>('../../../resources/js/**/*.{vue,ts}', {
    query: '?raw',
    import: 'default',
    eager: true,
});

// One class attribute or string: Prettier keeps each on its own line
const CLASS_LIST = /["'`]([^"'`\n]*)["'`]/g;
// `peer-focus-visible:` too: the ring drawn on the box or circle of a hidden native input
const RING = /(?<![\w-])((?:peer-)?focus(?:-visible)?):ring-\d/g;

function wrongOutlines(source: string): string[] {
    return [...source.matchAll(CLASS_LIST)]
        .map(([, classes = '']) => classes)
        .filter((classes) =>
            [...classes.matchAll(RING)].some(
                ([, state]) => !classes.split(/\s+/).includes(`${state}:outline-hidden`)
            )
        );
}

describe('focus ring', () => {
    it('replaces the outline of the browser, never adds to it', () => {
        const offenders = Object.entries(SOURCES).flatMap(([path, source]) =>
            wrongOutlines(source).map((classes) => `${path}: ${classes}`)
        );

        expect(offenders).toEqual([]);
    });

    it('draws it in a colour of the site', () => {
        // `focus:border-primary` and `focus:ring-primary` do not exist: the ring falls back to the
        // colour of the text. The scale does (`primary-500`)
        const offenders = Object.entries(SOURCES)
            .filter(([, source]) => /\bfocus:(?:border|ring)-primary(?![\w-])/.test(source))
            .map(([path]) => path);

        expect(offenders).toEqual([]);
    });

    it('spots a ring without its hidden outline', () => {
        // Two borders at once, or none with forced colours
        expect(wrongOutlines('class="border focus:ring-2 focus:ring-primary"')).toHaveLength(1);
        expect(wrongOutlines('class="border focus:outline-none focus:ring-2"')).toHaveLength(1);
        expect(wrongOutlines('class="peer-focus-visible:ring-2"')).toHaveLength(1);
        expect(wrongOutlines('class="border focus:outline-hidden focus:ring-2"')).toEqual([]);
        // The colour alone draws nothing: it goes with a ring set elsewhere
        expect(wrongOutlines("'border-error focus:ring-error': hasError")).toEqual([]);
    });
});
