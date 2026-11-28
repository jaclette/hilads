# Product

<!-- impeccable:product-schema 1 -->

## Platform

adaptive

The native app (iOS and Android, Expo / React Native) is the product; the mobile-first web app mirrors it (web parity). **One shared Hilads visual design on both operating systems**, not each OS's own style: only platform *behaviors* follow the OS (back gesture, safe areas, keyboard, haptics, notifications). `adaptive` is recorded so native guidance for both platforms applies to behavior, not to the visual language.

## Users

Daily players: people who open Hilads to play the Daily Challenge, one photo a day answering the same prompt as everyone else, posted for the city they are in. They come back for the next prompt, to see how other cities answered, and for their streak, points and rank. Locals and travelers both play; a traveler plays for the city they are visiting.

## Product Purpose

Make cities feel alive through people, around one shared daily game. Each day one prompt (a dish, a drink, a corner of the street) is answered in every city at once; players represent their city and see the world's answers side by side. Chat, plans, Members and Wave exist to turn that shared moment into contact between real people in a city.

Success: players come back the next day, and a city's few players see each other and connect.

## Positioning

**Your city vs the world.** The same daily prompt answered in every city at the same time: you play for your city, and you see how the world answered it. A photo app, a meetup app or a travel app can't truthfully claim that shared, simultaneous, city-by-city game.

## Operating Context

- A daily ritual: a new challenge each morning, a reminder in the evening, results the next day.
- Played outside, on a phone, often one-handed, often on the move or while traveling.
- Players post for the city they are in now (GPS, picked, or their city link), never for a browsed city.
- Social layer around the game: the Hi chat of each city and of the World, plans, Members (who is here now, Wave 👋), friends, DMs, photo comments.
- Different Worlds: a daily short video series (TikTok / Reels / Shorts) built from the same city-comparison idea, produced from single-source data.

## Capabilities and Constraints

- Four tabs: Today · World · Map · Passport; Hi chat opens from Today. Points, seasons, ranks, streaks, Local Pass, souvenirs, Launch Season contest.
- 19 languages. Brand terms stay in English in every locale (Hi, Hilads, vibe, plans names per the i18n style guide); French uses *tu*.
- Every screen works in light, dark and the seasonal palette (e.g. Halloween).
- **Small audience today:** a few photos a day worldwide, a handful of players per city. Every screen must look good with 0 to 5 items, and still scale to many.
- **No fabricated activity.** Seed, demo and test accounts never count as people. Editorial content is allowed only when clearly labelled as Hilads (Hilads picks, Question of the day), never presented as user activity.
- Not Saigon-centric: Saigon is a launch city, not a design anchor.
- Lightweight identity: guests can browse and play parts of the app; an account unlocks posting, DMs, friends, waves.
- Stack: Expo SDK 58 app (OTA updates via EAS within a runtime), React + Vite web, PHP API on Render, Postgres, R2 storage.

## Brand Commitments

- Name: Hilads. Tagline in the store and site: "Play local. Compare global." / "Same challenge. Different worlds."
- Tone: joyful, playful, simple. **A game first.** Positive framing about every place and person; humor from true facts only.
- Logo and brand assets in `docs/logo/` and the apps' asset folders.

## Evidence on Hand

- Real player photos and city data in production (small volume).
- Store screenshots pipeline with demo data (`scripts/store-screenshots`), clearly demo.
- Different Worlds packages built from named single sources (UN Tourism, TasteAtlas, Numbeo…), in `docs/worlds/` (untracked).
- No testimonials, press quotes, user counts or rankings claims are on hand: future work must not invent them.

## Product Principles

1. **The game comes first.** Every surface should help someone play today's challenge, see the world's answers, or come back tomorrow.
2. **Make a small city feel alive without faking it.** Design for 0–5 real items; show real people and real activity, label editorial content as Hilads.
3. **One tap to act.** Primary actions are visible and thumb-reachable; no hidden features, no extra steps.
4. **Your city, the world's answer.** Always pair the local (my city, my photo) with the global (other cities, the same prompt).
5. **Joy over polish.** Playful and warm, simple to read in any of 19 languages.

## Accessibility & Inclusion

- 19 languages including right-to-left (Arabic), long strings (German, Vietnamese diacritics) and CJK/Thai/Devanagari scripts.
- System font scaling up to 200% must keep headers and key actions readable (verified on the Hi header, 2026-11-28).
- Light, dark and seasonal palettes all meet contrast for text; reduced motion respected.
