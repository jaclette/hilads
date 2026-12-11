// The teaser's own Remotion entry (teaser.mjs bundles it), apart from src/index.jsx.
import { Composition, registerRoot } from 'remotion';
import { withFonts } from '../fonts.jsx';
import { TeaserVideo } from './Teaser.jsx';

const Teaser = withFonts(TeaserVideo);

function Root() {
  return (
    <Composition id="Teaser" component={Teaser} width={1080} height={1920} fps={30} durationInFrames={540}
      defaultProps={{ scenes: [], clips: {}, track: null, total: 540 }}
      calculateMetadata={({ props }) => ({ durationInFrames: props.total })} />
  );
}

registerRoot(Root);
