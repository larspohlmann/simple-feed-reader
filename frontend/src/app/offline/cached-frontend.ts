const WORKER_CACHE_PREFIX = 'ngsw:';

/** Removes the service worker and every build it holds, so the next page load comes from the
 *  server. The app registers the worker again once it has started. */
export async function dropCachedFrontend(): Promise<void> {
  const registration = await navigator.serviceWorker.getRegistration();
  await registration?.unregister();
  const names = await caches.keys();
  await Promise.all(
    names.filter((name) => name.startsWith(WORKER_CACHE_PREFIX)).map((name) => caches.delete(name)),
  );
}
