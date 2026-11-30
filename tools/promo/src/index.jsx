import { Composition, Still, registerRoot } from 'remotion';
import { PromoVideo, PromoSlide } from './Promo.jsx';
import { StoryFrame } from './Stories.jsx';
import { WorldsVideo, worldsTiming } from './Worlds.jsx';
import { RaceVideo, ReactionRanking, reactionSeconds } from './Reaction.jsx';
import { raceSeconds } from './reactionTiming.js';
import { WhereVideo } from './Where.jsx';
import { whereTiming } from './whereTiming.js';
import { MomentVideo } from './Moment.jsx';
import { momentTiming } from './momentTiming.js';
import { withFonts } from './fonts.jsx';
import { RedditDemo, DEMO_FPS, END_FRAMES, demoFrames } from './RedditDemo.jsx';

// Every composition lays out once its fonts are loaded (fonts.jsx).
const Video = withFonts(PromoVideo), Story = withFonts(StoryFrame), Worlds = withFonts(WorldsVideo), Reaction = withFonts(ReactionRanking),
  Race = withFonts(RaceVideo), Where = withFonts(WhereVideo), Moment = withFonts(MomentVideo), Slide = withFonts(PromoSlide), Demo = withFonts(RedditDemo);

// Props come from render.mjs ({locale, data, cities, clip, timing}); the
// defaults let `npm run studio` open without a render.
const sample = {
  locale: 'en',
  data: {
    yesterday: { theme: 'sip', themeName: { en: 'Drinks', fr: 'Boissons' }, question: { en: 'How does the world say cheers?', fr: 'Comment le monde dit santé ?' } },
    today: { theme: 'get_around', themeName: { en: 'Get around', fr: 'En route' }, question: { en: 'Take the ride locals take to work.', fr: 'Prends le trajet des locaux pour aller bosser.' } },
  },
  cities: [],
  clip: null,
  timing: { clip: 0, hook: 75, city: 30, end: 60, cities: 0, total: 60 },
};

function Root() {
  return (
    <>
      <Composition id="Video" component={Video} width={1080} height={1920} fps={30} durationInFrames={60}
        defaultProps={sample} calculateMetadata={({ props }) => ({ durationInFrames: props.timing.total })} />
      <Composition id="Story" component={Story} width={1080} height={1920} fps={30} durationInFrames={150}
        defaultProps={{ frame: 'help', locale: 'en', halloween: true, photo: null, still: false, guide: false }} />
      <Composition id="Worlds" component={Worlds} width={1080} height={1920} fps={30} durationInFrames={90}
        defaultProps={{ slides: [{ kind: 'hook', text: 'Same night, October 31. Seven countries, seven very different Halloweens.' }] }}
        calculateMetadata={({ props }) => ({ durationInFrames: Math.max(1, worldsTiming(props.slides).total) })} />
      <Composition id="Reaction" component={Reaction} width={1080} height={1920} fps={30} durationInFrames={10 * 30}
        calculateMetadata={({ props }) => ({ durationInFrames: Math.round(reactionSeconds(props.mode) * 30) })}
        defaultProps={{ headline: 'The 20 biggest beer drinkers 🍺', detail: '#1 has won for 32 years.', source: 'Source: Kirin', highlight: ['Vietnam'], clip: null,
                        rows: [{ rank: 1, country: 'Czech Republic', flag: null, value: 148.8, unit: 'L' }, { rank: 2, country: 'Lithuania', flag: null, value: 110.6, unit: 'L' }] }} />
      <Composition id="Race" component={Race} width={1080} height={1920} fps={30} durationInFrames={20 * 30}
        calculateMetadata={({ props }) => ({ durationInFrames: Math.round(raceSeconds(props.years ?? [0], props) * 30) })}
        defaultProps={{ headline: 'Race', years: [2000], series: [], source: '' }} />
      <Composition id="Where" component={Where} width={1080} height={1920} fps={30} durationInFrames={10 * 30}
        calculateMetadata={({ props }) => ({ durationInFrames: Math.round(whereTiming(props.clip?.seconds ?? 0, (props.choices ?? []).length, props.audioSeconds ?? null).total * 30) })}
        defaultProps={{ hook: 'Where is this bar? 🌍', choices: [{ label: 'Bangkok' }, { label: 'Barcelona' }, { label: 'Saigon', correct: true }],
                        reveal: { flag: null, emoji: '🇻🇳', city: 'Saigon', country: 'Vietnam' }, revealLine: 'Yes, this is Vietnam.', question: 'Did you get it right?', clip: null }} />
      <Composition id="Moment" component={Moment} width={1080} height={1920} fps={30} durationInFrames={6 * 30}
        calculateMetadata={({ props }) => ({ durationInFrames: Math.max(1, Math.round(momentTiming(props).total * 30)) })}
        defaultProps={{ clip: null, still: null, captions: [{ text: "Cat's world 😌", from: 0, to: 1.4 }, { text: "Dog's world 😒", from: 1.4, to: 2.81 }],
                        freeze: { at: 2.81, zoom: { x: 0.436, y: 0.568, scale: 2 }, texts: [{ text: 'Same human. Different worlds.', accent: 'Different worlds', seconds: 1.5 },
                                                                                       { text: 'Is your dog this jealous too? 👇', seconds: 1.5 }] } }} />
      <Composition id="RedditDemo" component={Demo} width={1080} height={1350} fps={DEMO_FPS} durationInFrames={END_FRAMES}
        defaultProps={{ steps: [] }} calculateMetadata={({ props }) => ({ durationInFrames: demoFrames(props.steps) })} />
      <Still id="Slide"component={Slide} width={1080} height={1350} defaultProps={{ ...sample, slide: { kind: 'end' } }} />
    </>
  );
}

registerRoot(Root);
