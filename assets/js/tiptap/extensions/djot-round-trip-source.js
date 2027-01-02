import { Extension } from 'https://esm.sh/@tiptap/core@2';

export const DjotRoundTripSource = Extension.create({
    name: 'djotRoundTripSource',

    addGlobalAttributes() {
        return [
            {
                types: ['paragraph', 'heading'],
                attributes: {
                    djotSrc: {
                        default: null,
                        keepOnSplit: false,
                        parseHTML: element => element.getAttribute('data-djot-src'),
                        renderHTML: () => ({}),
                    },
                    djotPlain: {
                        default: null,
                        keepOnSplit: false,
                        parseHTML: element => element.getAttribute('data-djot-plain'),
                        renderHTML: () => ({}),
                    },
                },
            },
            {
                types: ['heading'],
                attributes: {
                    // The "Heading Level Shift" setting renders another level than the authored one
                    djotLevel: {
                        default: null,
                        parseHTML: element => {
                            const source = parseInt(element.getAttribute('data-djot-source-level'), 10);
                            return source >= 1 && source <= 6 ? { source, rendered: parseInt(element.tagName.charAt(1), 10) } : null;
                        },
                        renderHTML: () => ({}),
                    },
                },
            },
            {
                types: ['link'],
                attributes: {
                    djotAutolink: {
                        default: false,
                        parseHTML: element => element.getAttribute('data-djot-autolink') === '1',
                        renderHTML: () => ({}),
                    },
                },
            },
        ];
    },
});

export default DjotRoundTripSource;
