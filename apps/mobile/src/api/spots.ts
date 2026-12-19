import { api } from './client';
import type { DailyThemeKey } from '@/types';


/** A spot (V3-03): a Hilads place with approved proofs. */
export interface Spot {
  id:               string;
  name:             string;
  lat:              number;
  lng:              number;
  city:             { id: number; name: string | null; country?: string | null } | null;
  themes:           DailyThemeKey[];
  tags:             string[];
  proofCount:       number;
  votes:            number;
  votesWeek:        number;
  validatedByLocal: boolean;
  /** The spot of its city's first approved proof ever: "Spot #1 in Saigon" (the city's name). */
  pioneerCity?:     string | null;
  priceRange:       { min: number; max: number; median?: number; currency: string } | null;
  lastProofDate:    string | null;
  /** The most voted approved proof (ties: the most recent), credited to `by` (its author's username). */
  cover:            { photoUrl: string | null; thumbUrl: string | null; caption: string | null;
                      /** The cover as a round photo for the map's pin labels (uploaded photos only). */
                      pinUrl?: string | null; proofId?: string | null; by?: string | null;
                      /** A Hilads pick's photo credit ("Jane Doe / Unsplash"), instead of `by`. */
                      credit?: string | null };
  /** A Hilads pick (editorial spot): its "Good to know"; pickOnly while no player answered there. Never an answer. */
  pick?:            { note: string | null; pickOnly: boolean } | null;
  /** GET /spots/near only. */
  distanceM?:       number;
}

/** A Hi plan as a dated pin (GET /map with a cityId). */
export interface PlanPin {
  id:               string;
  title:            string;
  lat:              number;
  lng:              number;
  startsAt:         number;
  endsAt:           number;
  recurring:        boolean;
  participantCount: number;
}

/** Photos posted "around my neighborhood": one soft area per ~400 m cell (never a person's spot). */
export interface MapArea {
  id:            string;
  lat:           number;
  lng:           number;
  count:         number;
  lastProofDate: string | null;
  cover:         { photoUrl: string | null; thumbUrl: string | null; pinUrl: string | null };
  proofIds:      string[];
}

export interface MapData {
  spots:     Spot[];
  /** Absent from a server before photo location privacy. */
  areas?:    MapArea[];
  truncated: boolean;
  plans:     PlanPin[];
  city:      { id: number; name: string; lat: number; lng: number } | null;
}

export type Bbox = [number, number, number, number];   // minLng, minLat, maxLng, maxLat

function cityNumber(cityId?: string | number | null): string | number | undefined {
  if (cityId === null || cityId === undefined) return undefined;
  return typeof cityId === 'string' ? cityId.replace(/^city_/, '') : cityId;
}

function bboxParam(b?: Bbox | null): string | undefined {
  return b ? b.map(n => n.toFixed(5)).join(',') : undefined;
}

/** GET /map: spots in the city or the area (most voted first) and, with a cityId, its Hi plans. */
export function fetchMap(opts: { cityId?: string | number | null; bbox?: Bbox | null; theme?: string | null }): Promise<MapData> {
  return api.get<MapData>('/map', {
    params: { cityId: cityNumber(opts.cityId), bbox: bboxParam(opts.bbox), theme: opts.theme ?? undefined },
  });
}

/** A city bubble of the World map: its centre and spot count. */
export interface MapCity {
  city:  { id: number; name: string; country: string | null; lat: number; lng: number };
  spots: number;
  /** Where its spots are, [minLng, minLat, maxLng, maxLat] (2026-12-19): a tap flies there at once. Absent: an older API. */
  bounds?: [number, number, number, number] | null;
}

/** GET /map/cities: every city with spots (in the theme), most spots first. */
export function fetchMapCities(theme?: string | null): Promise<{ items: MapCity[] }> {
  return api.get('/map/cities', { params: { theme: theme ?? undefined } });
}

/** GET /spots/search: spots whose name or dish tags match, in the city or the area. */
export function searchSpots(q: string, opts: { cityId?: string | number | null; bbox?: Bbox | null }): Promise<{ items: Spot[] }> {
  return api.get('/spots/search', { params: { q, cityId: opts.bbox ? undefined : cityNumber(opts.cityId), bbox: bboxParam(opts.bbox) } });
}

export interface SpotPhoto {
  id:               string;
  photoUrl:         string;
  thumbUrl:         string | null;
  caption:          string | null;
  price:            { amount: number; currency: string } | null;
  date:             string | null;
  theme:            DailyThemeKey | null;
  user:             { id: string; username: string | null; displayName: string | null; photoUrl: string | null };
  isLocal:          boolean;
  voteCount:        number;
  validatedByLocal: boolean;
  /** A Hilads pick's photo: its credit instead of the author, no votes. */
  pick?:            boolean;
  credit?:          string | null;
}

export interface SpotDetail {
  spot:     Spot;
  ranking:  { week: number | null; alltime: number | null; cityName: string | null; cityCountry?: string | null } | null;
  photos:   { items: SpotPhoto[]; nextOffset: number | null };
  captions: { text: string; date: string | null; username: string | null }[];
}

/** GET /spots/{id}: a spot with its ranking, photos (paged) and latest captions. */
export function fetchSpot(id: string, offset = 0, guestId?: string | null): Promise<SpotDetail> {
  return api.get<SpotDetail>(`/spots/${id}`, { params: { offset: offset || undefined, guestId: guestId ?? undefined } });
}
