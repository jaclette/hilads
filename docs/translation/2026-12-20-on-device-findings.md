# On-device translation: findings of 20 December 2026 (paused)

Status: on hold (owner, 2026-12-20). The 2.3.0 on-device build is dropped for now; only the Google Translate link
(step 1) goes ahead, by OTA. This note keeps what was measured so the work can be picked up later.

## Library considered

- Google ML Kit, on-device translation (`com.google.mlkit:translate:17.0.3`) and language identification
  (`com.google.mlkit:language-id:17.0.6`) on Android; the same on iOS (`GoogleMLKit/Translate`, iOS 15.5+; the app's
  minimum is 16.4). Covers all 19 app languages (Tagalog as `tl`). Chinese: one model, Simplified output only (zh-hant
  readers would get Simplified). Portuguese: one model for pt-br and pt-pt.
- Apple's Translation framework was not chosen: no Filipino, Apple's own download sheet (no custom size or percent),
  iOS 18 for this use.
- Android already ships ML Kit (barcode scanning, through expo-camera). iOS does not.

## Measured (Android emulator, Pixel 6a image, API 37, throwaway test app, 2026-12-20)

- Model size on disk, per language (each holds both directions with English): es 44.5 MB, fr 44.4 MB, id 47.5 MB,
  tl 44.4 MB, ms 44.0 MB. English needs no download. Two non-English languages (a French reader translating Spanish)
  need both models (about 89 MB).
- Stored in the app's `no_backup/com.google.mlkit.translate.models/` (not backed up, removed on uninstall).
- Download time: 70 to 100 s per language on the emulator's connection.
- App size (Android, arm64): about +17 MB installed (libtranslate_jni.so 16.4 MB, language id 1.0 MB + 0.3 MB model).
  iOS not measured.
- Speed: detection about 1 ms per text; translation 5 to 20 ms per short text, 50 to 800 ms for the first one after
  loading a language.
- Android's ML Kit gives no download progress (iOS returns a Progress). A percent on Android would mean watching
  `no_backup/com.google.mlkit.translate.models/temp/` grow against the known size.

## Detection issues

- Tagalog is returned as `fil`; the translator needs `tl` (TranslateLanguage.fromLanguageTag("fil") is null).
- Short informal Tagalog is often undetermined: 6 of 10 test messages came back `und`.
- Indonesian slang was sometimes detected as Malay (`ms`) or Javanese (`jv`); "Wkwk fotonya lucu bgt" came back `und`.
- Short or emoji-led texts come back `und` ("HAHAHAHA 😂😂", "Volovanes de jaiba 💕").
- English written by Indonesian and Philippine players was detected as English every time.
- Fixes proposed: lower confidence threshold; map fil → tl; treat ms and jv as id; on `und` for a real sentence
  (3+ words), still offer "Translate", opening Google Translate with sl=auto.

## Our data

- Public texts (city chats, comments, captions, bios) hold 9 Spanish texts, a few French ones, no Indonesian and no
  Tagalog: players from Indonesia and the Philippines write in English. Direct messages hold 17 Spanish ones (not read).
- So the test used the real Spanish and French texts plus 10 Indonesian and 10 Tagalog chat-style sentences written for
  the test.

## The test (source → ML Kit, to English unless marked)

Spanish (real):
- Caminar en el barrio → Walking in the neighborhood (to French: Marcher dans le quartier)
- Vivo para viajar, viajo para vivir. 🌾 Jaiba veracruzana en tierras tapatías 🇲🇽 → I live to travel, I travel to live. 🌾 JAIBA VERACRUZANA IN LAND TAPATÍAS 🇲🇽
- Me gusta la noche en el verano. La comida callejera y disfrutar de salidas en bicicleta → I like the night in the summer. Street food and enjoy bicycle outlets
- Apasionado por el mundo y su hermosa biodiversidad, capturo cada momento, Amo el mar! → Passionate about the world and its beautiful biodiversity, Capture every moment, I love the sea!
- Amo la fotografía, soy ingeniera forestal → I love photography, I'm Forestry Engineer
- Volovanes de jaiba 💕 → Volovanes of Jaiba 💕 (detected: und)
- Enchufe de dos clavijas → Plug two pins
- Alguien feliz comprando café → Someone happy buying coffee
- Marathoner 🙌🏼 Vivo para viajar, viajo para vivir. → Marathoner 🙌🏼 Live to travel, I travel to live. (detected: und)

French (real):
- Je sais mais il faudrait que je sois sur Paris pour ça 😉 demain je te donnerai la preuve en photo 😉 → I know but I would have to be on Paris for that 😉 tomorrow I will give you the photo proof 😉
- Il paraît que y'a une terrasse super sympa avec un rooftop de ouf → It seems that there is a super nice terrace with a rooftop of phew

Indonesian (written for the test):
- Enak banget sih ini, wajib coba kalau ke Jogja! → It's really good, it's obliged to try to Jogja!
- Aku lagi nongkrong di kafe deket kantor, ada yang mau gabung? → I'm hanging out in the cafe near the office, anyone wants to join?
- Wkwk fotonya lucu bgt 😂 → Wkwk the picture is funny bgt 😂 (detected: und)
- Kok sepi ya chatnya hari ini → How come it's quiet today's chat
- Udah makan belum? Aku laper parah → Have you eaten yet? I'm a severe report
- Mantap, pemandangannya keren abis! → Steady, the scenery is cool! (detected: ms)
- Gak nyangka hujan deres banget sore ini → Don't think the rain is really hard this afternoon (detected: jv)
- Siapa yang dari Bandung? Kenalan dong → Who is from Bandung? Dong's acquaintance
- Makasih ya udah vote fotoku 🙏 → Thanks for a vote photo of me 🙏
- Besok aku ke pantai, ada rekomendasi? → Tomorrow I go to the beach, have any recommendations?

Tagalog (written for the test; source forced to tl):
- Ang sarap nito grabe, balik ako dito next week! → It's a grave, I'm back here next week!
- Sino taga Cebu dito? Tara kain tayo → Who is Cebu here? Tara WE
- Hala ang ganda ng view 😍 → Hala nice view 😍
- Ingat kayo sa daan, ang lakas ng ulan → Take care of you on the road, the rain strength
- Salamat sa vote mo ha! 🙏 → Thank you for the vote you ha! 🙏
- Gutom na ako, saan masarap kumain dito? → I'm hungry, where is it delicious to eat here?
- Ang init ngayon sa Manila, sobra → The heat now in Manila, surplus
- Grabe yung traffic sa EDSA kanina → Grabe Yung Traffic in EDSA lately
- Kain muna bago gala hehe → Cain before gala hehe
- Ano masasabi niyo sa photo ko? → What can you tell my photo?

Verdict: Spanish and French good enough for chat; Indonesian fine on standard sentences, weak on slang; Tagalog weak on
informal text.

## Open risks noted

- iOS: Google lists the x86_64 simulator as unsupported for Translate (known issues); others report the Apple-silicon
  simulator too. Translation would likely be testable only on a real iPhone, and might break simulator builds of the app.
- A new native build would need its own runtime (2.3.0) in apps/mobile/store-builds.json; the same JS must detect the
  module at runtime (requireOptionalNativeModule) and fall back to Google Translate on older builds.

## For the next native build

- Include an in-app browser module (expo-web-browser: Chrome Custom Tabs on Android, the Safari view on iOS), so
  "Translate" opens the Google Translate web page inside the app on both platforms
  (`https://translate.google.com/?sl=auto&tl=<app language>&text=<text, 500 characters max>&op=translate`) instead
  of the Android share sheet. The player stays in Hilads and comes back with the close button; the share sheet stays
  only as the fallback when the browser cannot open, and on older builds (detect the module at runtime).
- Verify on a real Android device that the Custom Tab shows the page with the text filled in and does not hand off to
  the Google Translate app (that app catches translate.google.com links and drops the text, 890d1f5f3).
- Until then, Android keeps the share sheet (src/lib/translate.ts). Checked 2026-12-20: no in-app browser module in
  the store builds (Android 2.2.6 build 315, iOS 2.2.4 build 168), so it cannot ship by app update.

Update 2026-12-20: done in 2.2.7 (runtime 2.2.7, iOS build 169, Android versionCode 316, expo-web-browser 58.1.0).
Tested on an Android emulator (API 37, Chrome, no Google Translate app installed): the photo caption "Caminar en el
barrio" -> Translate opens a Chrome Custom Tab inside Hilads' task on translate.google.com with the text filled in,
Spanish detected, English target, "Walking in the neighborhood"; Close and Android back return to the photo. Still to
check on a real Android phone WITH the Google Translate app installed: that the Custom Tab does not hand off to it.
