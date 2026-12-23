import { api } from './client';
import type { DailyProof } from '@/types';
import type { Season } from './daily';

/** The Ranks tab (V6): GET /ranks. */
export type RanksTab = 'photos' | 'players' | 'cities';
export type RanksPeriod = 'today' | 'yesterday' | 'week' | 'season' | 'alltime';
/** friends (2026-12-23): me and my friends, the World's numbers (Photos and Players; signed in). */
export type RanksScope = 'city' | 'world' | 'friends';

export interface RankCity { id: number; name: string; country: string | null }
export interface PlayerEntry {
  rank: number; prevRank: number | null; points: number;
  user: { id: string; displayName: string | null; username: string | null; photoUrl: string | null; isLocal: boolean };
  city: RankCity | null;
  gap?: number; next?: { displayName: string | null; username: string | null };
}
export interface CityEntry {
  rank: number; prevRank: number | null; city: RankCity; photos: number; players: number; likes: number;
  gap?: number; next?: { name: string; country: string | null };
}
interface Base { tab: RanksTab; period: RanksPeriod; scope: RanksScope; cityId: number | null; date: string; season?: Season;
  /** scope friends: how many friends (0 = the "Add friends" card). */
  friends?: number }
export type PlayersRanks = Base & { entries: PlayerEntry[]; me: PlayerEntry | null; total: number; played?: boolean };
export type CitiesRanks  = Base & { entries: CityEntry[]; mine: CityEntry | null; total: number };
/** My best photo of the period: its rank and the likes it needs to pass the one above (null at #1). */
export interface MyBestPhoto { rank: number; proofId: string; votes: number; comments: number; gap: number | null;
  /** scope friends: the friend whose photo is above mine. */
  next?: { displayName: string | null; username: string | null } }
/** A page of the photos ranking (likes, then the earliest posted); rank comes from the server. */
export type PhotosRanks  = Base & {
  /** prevRank (week): the rank in yesterday's standing, null = new on the board. */
  items: { rank: number; prevRank?: number | null; proof: DailyProof }[]; total?: number; nextOffset?: number | null; me?: MyBestPhoto | null;
  cityBest?: { proof: DailyProof }[]; endsAt?: number | null; played?: boolean;
  /** Today, no liked photo yet: today's photos, newest first ("Be the first to vote"). */
  unliked?: DailyProof[];
  /** Today, no photo at all: yesterday's podium, so the screen is never empty. */
  yesterdayTop?: { rank: number; proof: DailyProof }[];
};

export function fetchRanks(tab: 'players', o: { period: RanksPeriod; scope: RanksScope; cityId?: number | null; fresh?: boolean }): Promise<PlayersRanks>;
export function fetchRanks(tab: 'cities', o: { period: RanksPeriod; cityId?: number | null; fresh?: boolean }): Promise<CitiesRanks>;
export function fetchRanks(tab: 'photos', o: { period: RanksPeriod; scope: RanksScope; cityId?: number | null; offset?: number; fresh?: boolean }): Promise<PhotosRanks>;
export function fetchRanks(tab: RanksTab, o: { period: RanksPeriod; scope?: RanksScope; cityId?: number | null; offset?: number; fresh?: boolean }): Promise<unknown> {
  // fresh: pull to refresh, the server skips its rankings cache (2026-12-21).
  return api.get('/ranks', { params: { tab, period: o.period, scope: o.scope ?? 'world', cityId: o.cityId ?? undefined, offset: o.offset || undefined,
                                       fresh: o.fresh ? 1 : undefined } });
}
