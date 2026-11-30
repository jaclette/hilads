import { useTranslation } from 'react-i18next';
import { IconButton } from '@/ui';
import { useChatMute } from './mute';

/** The chat header's mute switch (a bell, crossed out while muted). */
export function MuteButton({ target }: { target: string | null }) {
  const { t } = useTranslation('common');
  const { muted, toggle } = useChatMute(target);
  if (!target) return null;
  return <IconButton icon={muted ? 'notifications-off-outline' : 'notifications-outline'} onPress={toggle}
                     label={muted ? t('hiHub.unmute') : t('hiHub.mute')} testID="chat-mute" />;
}
