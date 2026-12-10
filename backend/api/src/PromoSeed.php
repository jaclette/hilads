<?php

declare(strict_types=1);

/**
 * The teaser campaign's first posts (2026-12-10, the owner's texts), loaded once by migrate.php into an empty
 * promo_posts (PromoPlanner::seed). Each: [short id, channel, angle, Saigon time or null, status, text, reply, notes, asset].
 */
final class PromoSeed
{
    private const THREADS_REPLY = "Here's where you guess and sign up → {{link}} · Free, 18+. The trip unlocks at {{goal}} players.";
    private const STORY_LINK = 'Link sticker to {{link}}. Me talking to camera when possible, no Vietnam imagery.';

    public const POSTS = [
        ['t1', 'threads', 'guess', '2026-12-10T19:00', 'ready', "You like taking photos and you like travelling? I've got something for you. Hilads, the photo app I'm building, is offering one player a week away: 7 days in a mystery destination. Vietnam, Japan or Mexico. What's your guess?", self::THREADS_REPLY],
        ['t2', 'threads', 'founder', '2026-12-11T19:00', 'ready', "A bit of context, because \"win a trip\" sounds like a scam. I'm one guy building a photo app on my own. Instead of buying ads, the prize is one player's week away. That's the whole plan.", self::THREADS_REPLY],
        ['t3', 'threads', 'game', '2026-12-12T19:00', 'ready', "What you'd actually do: one photo a day, on a theme. Today's is \"the one thing your fridge is never without\". Takes ten seconds. Mine is embarrassing. What's yours?", self::THREADS_REPLY,
            "The fridge challenge is December 10's. On December 12 the challenge is \"Find a drink in a strange container.\": change the line or move the post to December 10."],
        ['t4', 'threads', 'guess', '2026-12-13T19:00', 'ready', "If a friend offered you 7 days in Vietnam, Japan or Mexico, which would you take? Asking because that's the prize Hilads is offering, and I'd love to know what people hope for.", self::THREADS_REPLY],
        ['t5', 'threads', 'clue 1', '2026-12-14T19:00', 'ready', "A clue, since you've been nice: where the winner is going, breakfast happens on the street. Does that change your guess?", self::THREADS_REPLY],
        ['t6', 'threads', 'how', '2026-12-15T19:00', 'ready', "How you win it, no small print: post one photo a day from wherever you live, people vote, the best player after six weeks gets the trip. It starts February 1. You can sign up now.", self::THREADS_REPLY],
        ['t7', 'threads', 'results', '2026-12-16T19:00', 'ready', "{{guesses}} of you have guessed so far, and {{leader}} is winning. I'm keeping a straight face.", self::THREADS_REPLY],
        ['t8', 'threads', 'founder', '2026-12-17T19:00', 'ready', "Someone asked why the prize is a whole week away. Honestly? A week that someone will remember for years feels like a better use of a launch budget than a billboard.", self::THREADS_REPLY],
        ['t9', 'threads', 'game', '2026-12-18T19:00', 'ready', "My favourite thing about this app: the same photo challenge, the same day, in twelve cities. You see how other people live. The trip is the bonus.", self::THREADS_REPLY],
        ['t10', 'threads', 'guess', '2026-12-19T19:00', 'ready', "Vietnam for the food, Japan for the trains, Mexico for the colours. I'd be happy with any of the three. But only one is the answer. Which one are you hoping for?", self::THREADS_REPLY],
        ['t11', 'threads', 'clue 2', '2026-12-21T19:00', 'ready', "Second clue for the patient ones: there, crossing the road is a skill you learn on day one.", self::THREADS_REPLY],
        ['t12', 'threads', 'results', '2026-12-23T19:00', 'ready', "Quick update: {{leader}} is still ahead in the guesses. {{days_left}} days before I tell you if you're right.", self::THREADS_REPLY],
        ['t13', 'threads', 'countdown', '2026-12-25T19:00', 'ready', "A small gift idea for yourself: one week from now I reveal where the trip goes. If you love photos and travel, take ten seconds and guess.", self::THREADS_REPLY],
        ['t14', 'threads', 'clue 3', '2026-12-28T19:00', 'ready', "Last clue, and it's my favourite: the coffee takes its time. Drop by drop.", self::THREADS_REPLY],
        ['t15', 'threads', 'countdown', '2026-12-29T19:00', 'ready', "Three days. If you know someone who'd love a week away with their camera, send them this.", self::THREADS_REPLY],
        ['t16', 'threads', 'countdown', '2026-12-31T19:00', 'ready', "Tomorrow I tell you where. Last day to guess. Happy new year, wherever you are.", self::THREADS_REPLY],
        ['t17', 'threads', 'reveal', '2027-01-01T21:30', 'idea', "[write after the reveal: the answer, how many guessed right, how to sign up for February 1]", self::THREADS_REPLY,
            'After the reveal (January 1, 21:00 Saigon).'],

        ['f1', 'facebook_group', 'travel groups', null, 'idea', "Hi everyone. I love travelling and taking photos, and I guess most of you do too, so I wanted to share this here. I'm building a small photo game on my own, called Hilads. For its launch, the best player wins a week away: 7 days in a destination that stays a surprise until January 1. Vietnam, Japan or Mexico. I'd love to hear your guesses. It's free, 18+, and the trip unlocks once {{goal}} people play. Admins, tell me if this doesn't belong here and I'll remove it.", '{{link}}',
            'Travel groups. One per group, only with the admin\'s agreement. Reply = the first comment.'],
        ['f2', 'facebook_group', 'photography groups', null, 'idea', "A question from one photo lover to others: would you enjoy one small photo challenge a day, the same one for every city in the world? I built that. And for the launch, the best player wins a week away, offered by Hilads. I'm keeping the destination secret until January 1: Vietnam, Japan or Mexico. What would you guess?", '{{link}}',
            'Photography groups. One per group, only with the admin\'s agreement. Reply = the first comment.'],
        ['f3', 'facebook_group', 'nomad / expat groups', null, 'idea', "If you could take a week in Vietnam, Japan or Mexico, which one? I'm asking because one of them is the prize for a player of Hilads, the app I'm building. I live abroad myself and made it for people who like discovering places through photos. Answer on January 1.", '{{link}}',
            'Digital nomad / expat groups. One per group, only with the admin\'s agreement. Reply = the first comment.'],

        ['s1', 'instagram_story', 'guess', '2026-12-10T20:00', 'ready', "Frame 1, to camera: \"You like photos and travel? I've got a plan for you.\"\nFrame 2: \"Hilads is offering one person a week away. Mystery destination.\" + poll sticker: Vietnam / Japan / Mexico\nFrame 3: \"Guess and sign up here.\" + link sticker", null, self::STORY_LINK],
        ['s2', 'instagram_story', 'game', '2026-12-12T20:00', 'ready', "Frame 1: today's challenge card\nFrame 2: my own photo for it\nFrame 3: \"That's all you do. One photo a day. The best player gets the trip.\" + link sticker", null, self::STORY_LINK, "Today's challenge card + my photo"],
        ['s3', 'instagram_story', 'clue 1', '2026-12-14T20:00', 'ready', "Frame 1: \"A clue, because you asked.\"\nFrame 2: \"There, breakfast happens on the street.\"\nFrame 3: poll sticker again (Vietnam / Japan / Mexico) + link sticker", null, self::STORY_LINK],
        ['s4', 'instagram_story', 'results', '2026-12-17T20:00', 'ready', "Frame 1: \"{{guesses}} of you guessed.\"\nFrame 2: the results bars from the app\nFrame 3: \"Do you agree with them?\" + link sticker", null, self::STORY_LINK, 'Screenshot of the results bars'],
        ['s5', 'instagram_story', 'clue 2', '2026-12-21T20:00', 'ready', "Frame 1: \"A clue, because you asked.\"\nFrame 2: \"There, crossing the road is a skill you learn on day one.\"\nFrame 3: poll sticker again (Vietnam / Japan / Mexico) + link sticker", null, self::STORY_LINK],
        ['s6', 'instagram_story', 'countdown', '2026-12-25T20:00', 'ready', "Frame 1: countdown sticker to January 1, 14:00 UTC\nFrame 2: \"One week before I tell you where.\"\nFrame 3: link sticker", null, self::STORY_LINK],
        ['s7', 'instagram_story', 'clue 3', '2026-12-28T20:00', 'ready', "Frame 1: \"A clue, because you asked.\"\nFrame 2: \"The coffee takes its time. Drop by drop.\"\nFrame 3: poll sticker again (Vietnam / Japan / Mexico) + link sticker", null, self::STORY_LINK],
        ['s8', 'instagram_story', 'countdown', '2026-12-31T20:00', 'ready', "Frame 1: \"Tomorrow I tell you.\"\nFrame 2: poll sticker, last time (Vietnam / Japan / Mexico)\nFrame 3: link sticker", null, self::STORY_LINK],
    ];

    /**
     * The 2026-12-10 wording pass (the owner): the trip is a prize offered by Hilads, never paid by me, never a "7-day
     * trip". short id => the texts it replaces; a post whose text is still one of them gets the new seed text (edits
     * kept). T1's own entry includes the owner's edit of that afternoon.
     */
    public const REWORDED = [
        't1' => ["You like taking photos and you like travelling? I've got something for you. I'm sending one person on a 7-day trip, all paid by me. One catch: I'm not saying where yet. Vietnam, Japan or Mexico. What's your guess?"],
        't2' => ["A bit of context, because \"win a trip\" sounds like a scam. I'm one guy building a photo app on my own. Instead of buying ads, I'm paying for one player's trip. That's the whole plan."],
        't4' => ["If a friend offered you 7 days in Vietnam, Japan or Mexico, which would you take? Asking because I'm offering exactly that, and I'd love to know what people hope for."],
        't8' => ["Someone asked why I'd pay for a stranger's holiday. Honestly? A week that someone will remember for years feels like a better use of my launch money than a billboard."],
        'f1' => ["Hi everyone. I love travelling and taking photos, and I guess most of you do too, so I wanted to share this here. I'm building a small photo game on my own, and to launch it I'm paying for a 7-day trip for the best player. The destination is a surprise until January 1: Vietnam, Japan or Mexico. I'd love to hear your guesses. It's free, 18+, and the trip unlocks once {{goal}} people play. Admins, tell me if this doesn't belong here and I'll remove it."],
        'f2' => ["A question from one photo lover to others: would you enjoy one small photo challenge a day, the same one for every city in the world? I built that. And for the launch, the best player wins a 7-day trip that I'm paying for. I'm keeping the destination secret until January 1: Vietnam, Japan or Mexico. What would you guess?"],
        'f3' => ["If you could take a week in Vietnam, Japan or Mexico, which one? I'm asking because I'm giving one of them to a player of the app I'm building. I live abroad myself and made it for people who like discovering places through photos. Answer on January 1."],
        's1' => ["Frame 1, to camera: \"You like photos and travel? I've got a plan for you.\"\nFrame 2: \"I'm sending one person away for 7 days. Mystery destination.\" + poll sticker: Vietnam / Japan / Mexico\nFrame 3: \"Guess and sign up here.\" + link sticker"],
    ];

    private const THREADS_REPLY_FR = "Pour deviner et t'inscrire, c'est ici → {{link}} · Gratuit, 18 ans et +. Le voyage se débloque à {{goal}} joueurs.";

    /** The seed in French (2026-12-10, the owner: the whole set, tu): short id => [text, reply]. Copies "t1-fr"… linked to the English post, on /fr/join. */
    public const FR = [
        't1' => ["Tu aimes prendre des photos et tu aimes voyager ? J'ai quelque chose pour toi. Hilads, l'appli photo que je construis, offre à un joueur une semaine de voyage : 7 jours dans une destination mystère. Vietnam, Japon ou Mexique. Ton pronostic ?", self::THREADS_REPLY_FR],
        't2' => ["Un peu de contexte, parce que « gagne un voyage », ça sonne comme une arnaque. Je construis seul une appli photo. Au lieu d'acheter de la pub, le prix, c'est une semaine de voyage pour un joueur. C'est tout le plan.", self::THREADS_REPLY_FR],
        't3' => ["Ce que tu ferais vraiment : une photo par jour, sur un thème. Celui d'aujourd'hui : « la seule chose qui ne manque jamais dans ton frigo ». Ça prend dix secondes. La mienne est gênante. Et la tienne ?", self::THREADS_REPLY_FR],
        't4' => ["Si un ami t'offrait 7 jours au Vietnam, au Japon ou au Mexique, tu choisirais lequel ? Je demande parce que c'est le prix qu'offre Hilads, et j'aimerais savoir ce que les gens espèrent.", self::THREADS_REPLY_FR],
        't5' => ["Un indice, puisque tu es sympa : là où part le gagnant, le petit-déjeuner se prend dans la rue. Ça change ton pronostic ?", self::THREADS_REPLY_FR],
        't6' => ["Comment on le gagne, sans petites lignes : poste une photo par jour depuis chez toi, les gens votent, le meilleur joueur après six semaines gagne le voyage. Ça commence le 1er février. Tu peux t'inscrire dès maintenant.", self::THREADS_REPLY_FR],
        't7' => ["{{guesses}} d'entre vous ont déjà fait leur pronostic, et {{leader}} est en tête. Je garde mon sérieux.", self::THREADS_REPLY_FR],
        't8' => ["Quelqu'un m'a demandé pourquoi le prix est une semaine entière de voyage. Honnêtement ? Une semaine dont quelqu'un se souviendra pendant des années, ça me semble un meilleur usage d'un budget de lancement qu'un panneau publicitaire.", self::THREADS_REPLY_FR],
        't9' => ["Ce que je préfère dans cette appli : le même défi photo, le même jour, dans douze villes. Tu vois comment les autres vivent. Le voyage, c'est le bonus.", self::THREADS_REPLY_FR],
        't10' => ["Le Vietnam pour la cuisine, le Japon pour les trains, le Mexique pour les couleurs. Je serais ravi avec n'importe lequel des trois. Mais un seul est la bonne réponse. Lequel tu espères ?", self::THREADS_REPLY_FR],
        't11' => ["Deuxième indice pour les patients : là-bas, traverser la rue est une compétence qu'on apprend dès le premier jour.", self::THREADS_REPLY_FR],
        't12' => ["Petit point : {{leader}} est toujours en tête des pronostics. Encore {{days_left}} jours avant que je te dise si tu as raison.", self::THREADS_REPLY_FR],
        't13' => ["Une petite idée cadeau pour toi : dans une semaine, je révèle où part le voyage. Si tu aimes la photo et le voyage, prends dix secondes pour deviner.", self::THREADS_REPLY_FR],
        't14' => ["Dernier indice, et c'est mon préféré : le café prend son temps. Goutte à goutte.", self::THREADS_REPLY_FR],
        't15' => ["Trois jours. Si tu connais quelqu'un qui adorerait une semaine de voyage avec son appareil photo, envoie-lui ça.", self::THREADS_REPLY_FR],
        't16' => ["Demain, je te dis où. Dernier jour pour deviner. Bonne année, où que tu sois.", self::THREADS_REPLY_FR],
        't17' => ["[à écrire après la révélation : la réponse, combien ont deviné juste, comment s'inscrire pour le 1er février]", self::THREADS_REPLY_FR],
        'f1' => ["Bonjour à tous. J'adore voyager et prendre des photos, et j'imagine que c'est le cas de la plupart d'entre vous, alors je voulais partager ça ici. Je construis seul un petit jeu photo, Hilads. Pour son lancement, le meilleur joueur gagne une semaine de voyage : 7 jours dans une destination qui reste une surprise jusqu'au 1er janvier. Vietnam, Japon ou Mexique. J'aimerais beaucoup lire vos pronostics. C'est gratuit, 18 ans et +, et le voyage se débloque dès que {{goal}} personnes jouent. Admins, dites-moi si ce n'est pas le bon endroit et je le retire.", '{{link}}'],
        'f2' => ["Une question d'un amoureux de la photo à d'autres : aimeriez-vous un petit défi photo par jour, le même pour toutes les villes du monde ? J'ai construit ça. Et pour le lancement, le meilleur joueur gagne une semaine de voyage, offerte par Hilads. Je garde la destination secrète jusqu'au 1er janvier : Vietnam, Japon ou Mexique. Quel serait votre pronostic ?", '{{link}}'],
        'f3' => ["Si vous pouviez passer une semaine au Vietnam, au Japon ou au Mexique, ce serait lequel ? Je demande parce que l'un des trois est le prix pour un joueur de Hilads, l'appli que je construis. Je vis moi-même à l'étranger et je l'ai faite pour ceux qui aiment découvrir des lieux en photos. Réponse le 1er janvier.", '{{link}}'],
        's1' => ["Écran 1, face caméra : « Tu aimes la photo et le voyage ? J'ai un plan pour toi. »\nÉcran 2 : « Hilads offre à une personne une semaine de voyage. Destination mystère. » + sticker sondage : Vietnam / Japon / Mexique\nÉcran 3 : « Devine et inscris-toi ici. » + sticker lien", null],
        's2' => ["Écran 1 : la carte du défi du jour\nÉcran 2 : ma propre photo\nÉcran 3 : « C'est tout ce que tu fais. Une photo par jour. Le meilleur joueur gagne le voyage. » + sticker lien", null],
        's3' => ["Écran 1 : « Un indice, parce que tu l'as demandé. »\nÉcran 2 : « Là-bas, le petit-déjeuner se prend dans la rue. »\nÉcran 3 : de nouveau le sticker sondage (Vietnam / Japon / Mexique) + sticker lien", null],
        's4' => ["Écran 1 : « {{guesses}} d'entre vous ont deviné. »\nÉcran 2 : les barres de résultats de l'appli\nÉcran 3 : « Tu es d'accord avec eux ? » + sticker lien", null],
        's5' => ["Écran 1 : « Un indice, parce que tu l'as demandé. »\nÉcran 2 : « Là-bas, traverser la rue est une compétence qu'on apprend dès le premier jour. »\nÉcran 3 : de nouveau le sticker sondage (Vietnam / Japon / Mexique) + sticker lien", null],
        's6' => ["Écran 1 : sticker compte à rebours jusqu'au 1er janvier, 14:00 UTC\nÉcran 2 : « Plus qu'une semaine avant que je te dise où. »\nÉcran 3 : sticker lien", null],
        's7' => ["Écran 1 : « Un indice, parce que tu l'as demandé. »\nÉcran 2 : « Le café prend son temps. Goutte à goutte. »\nÉcran 3 : de nouveau le sticker sondage (Vietnam / Japon / Mexique) + sticker lien", null],
        's8' => ["Écran 1 : « Demain, je te dis. »\nÉcran 2 : sticker sondage, une dernière fois (Vietnam / Japon / Mexique)\nÉcran 3 : sticker lien", null],
    ];
}
