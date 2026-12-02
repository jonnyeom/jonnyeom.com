import { useCallback, useSyncExternalStore } from 'react';

/** Whether the media query matches; renders again when that changes. */
export default function useMediaQuery(media) {
    // The same function while the query is the same, so it doesn't subscribe again on every render.
    const subscribe = useCallback((onChange) => {
        const query = window.matchMedia(media);
        query.addEventListener('change', onChange);
        return () => query.removeEventListener('change', onChange);
    }, [media]);

    return useSyncExternalStore(subscribe, () => window.matchMedia(media).matches);
}
