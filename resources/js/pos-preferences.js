// Local visual settings only; cart and pending payment use their existing stores.
export function posPreferences(value = {}) {
    const number = (key, allowed, fallback) => allowed.includes(Number(value[key]))
        ? Number(value[key]) : fallback;
    return {
        enabled: value.enabled === true,
        density: ['compact','normal','accessible','list'].includes(value.density)?value.density:'normal',
        size: number('size', [0, 1, 2], 1),
        text: number('text', [1, 1.25, 1.5], 1),
        contrast: value.contrast === true,
        sound: value.sound === true,
        haptic: value.haptic === true,
        theme: value.theme === 'light' ? 'light' : 'dark',
        image: number('image', [.75, 1, 1.25], 1),
        buttons: number('buttons', [1, 1.15, 1.3], 1),
        columns: number('columns', [0, 1, 2, 3, 4, 5, 6], 0),
    };
}
