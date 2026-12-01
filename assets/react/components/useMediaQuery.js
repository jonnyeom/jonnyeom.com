import { useSyncExternalStore } from 'react';

/** Whether the media query matches; renders again when that changes. */
export default function useMediaQuery(media) {
    return useSyncExternalStore(
        (onChange) => {
            const query = window.matchMedia(media);
            query.addEventListener('change', onChange);
            return () => query.removeEventListener('change', onChange);
        },
        () => window.matchMedia(media).matches,
    );
}
