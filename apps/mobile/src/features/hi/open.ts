import type { useRouter } from 'expo-router';

type Router = ReturnType<typeof useRouter>;

/** The header Hi button: the Hi screen (conversations and people), for members and guests alike. */
export function openHi(router: Router, _member?: boolean): void {
  router.push('/chats' as never);
}
