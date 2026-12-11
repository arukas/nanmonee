import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const css = await readFile(new URL('../../resources/css/app.css', import.meta.url), 'utf8');

function block(selector) {
    const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const match = css.match(new RegExp(`^${escaped}\\s*\\{([^}]+)\\}`, 'm'));
    assert.ok(match, `Missing CSS block: ${selector}`);
    return match[1];
}

function declaration(body, property) {
    const match = body.match(new RegExp(`(?:^|;)\\s*${property}:\\s*([^;]+)`));
    assert.ok(match, `Missing ${property} declaration`);
    return match[1];
}

function token(name) {
    const match = css.match(new RegExp(`--${name}:\\s*(#[\\da-f]{6})`, 'i'));
    assert.ok(match, `Missing color token: ${name}`);
    return match[1];
}

function luminance(hex) {
    const channels = hex.slice(1).match(/.{2}/g).map((channel) => {
        const value = Number.parseInt(channel, 16) / 255;
        return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
}

function contrast(first, second) {
    const [lighter, darker] = [luminance(first), luminance(second)].sort((a, b) => b - a);
    return (lighter + 0.05) / (darker + 0.05);
}

test('primary button gradient endpoints keep white text readable', () => {
    const defaults = [token('purple'), token('purple-hover')];
    const hover = block('.button-primary:hover').match(/#[\da-f]{6}/gi) ?? [];
    const colors = [...defaults, ...hover];

    assert.equal(colors.length, 4);
    for (const color of colors) {
        assert.ok(contrast(color, '#ffffff') >= 4.5, `${color} has ${contrast(color, '#ffffff').toFixed(2)}:1 contrast with white`);
    }
});

test('form and editor boundaries remain visible against the input surface', () => {
    const inputBorder = declaration(block('input, select, textarea'), 'border').match(/#[\da-f]{6}/i)?.[0];
    const hoverBorder = declaration(block('input:hover, select:hover, textarea:hover'), 'border-color').match(/#[\da-f]{6}/i)?.[0];
    const editorBorder = declaration(block('.template-code-editor .cm-editor'), 'border').match(/#[\da-f]{6}/i)?.[0];
    const editorMetaBorder = declaration(block('.template-editor-meta'), 'border').match(/#[\da-f]{6}/i)?.[0];

    for (const color of [inputBorder, hoverBorder, editorBorder, editorMetaBorder]) {
        assert.ok(color, 'Every control boundary has a hex color');
        assert.ok(contrast(color, '#11141b') >= 3, `${color} has ${contrast(color, '#11141b').toFixed(2)}:1 contrast with the input surface`);
    }
});
