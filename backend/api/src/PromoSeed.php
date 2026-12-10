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
        ['t1', 'threads', 'guess', '2026-12-10T19:00', 'ready', "You like taking photos and you like travelling? I've got something for you. I'm sending one person on a 7-day trip, all paid by me. One catch: I'm not saying where yet. Vietnam, Japan or Mexico. What's your guess?", self::THREADS_REPLY],
        ['t2', 'threads', 'founder', '2026-12-11T19:00', 'ready', "A bit of context, because \"win a trip\" sounds like a scam. I'm one guy building a photo app on my own. Instead of buying ads, I'm paying for one player's trip. That's the whole plan.", self::THREADS_REPLY],
        ['t3', 'threads', 'game', '2026-12-12T19:00', 'ready', "What you'd actually do: one photo a day, on a theme. Today's is \"the one thing your fridge is never without\". Takes ten seconds. Mine is embarrassing. What's yours?", self::THREADS_REPLY,
            "The fridge challenge is December 10's. On December 12 the challenge is \"Find a drink in a strange container.\": change the line or move the post to December 10."],
        ['t4', 'threads', 'guess', '2026-12-13T19:00', 'ready', "If a friend offered you 7 days in Vietnam, Japan or Mexico, which would you take? Asking because I'm offering exactly that, and I'd love to know what people hope for.", self::THREADS_REPLY],
        ['t5', 'threads', 'clue 1', '2026-12-14T19:00', 'ready', "A clue, since you've been nice: where the winner is going, breakfast happens on the street. Does that change your guess?", self::THREADS_REPLY],
        ['t6', 'threads', 'how', '2026-12-15T19:00', 'ready', "How you win it, no small print: post one photo a day from wherever you live, people vote, the best player after six weeks gets the trip. It starts February 1. You can sign up now.", self::THREADS_REPLY],
        ['t7', 'threads', 'results', '2026-12-16T19:00', 'ready', "{{guesses}} of you have guessed so far, and {{leader}} is winning. I'm keeping a straight face.", self::THREADS_REPLY],
        ['t8', 'threads', 'founder', '2026-12-17T19:00', 'ready', "Someone asked why I'd pay for a stranger's holiday. Honestly? A week that someone will remember for years feels like a better use of my launch money than a billboard.", self::THREADS_REPLY],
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

        ['f1', 'facebook_group', 'travel groups', null, 'idea', "Hi everyone. I love travelling and taking photos, and I guess most of you do too, so I wanted to share this here. I'm building a small photo game on my own, and to launch it I'm paying for a 7-day trip for the best player. The destination is a surprise until January 1: Vietnam, Japan or Mexico. I'd love to hear your guesses. It's free, 18+, and the trip unlocks once {{goal}} people play. Admins, tell me if this doesn't belong here and I'll remove it.", '{{link}}',
            'Travel groups. One per group, only with the admin\'s agreement. Reply = the first comment.'],
        ['f2', 'facebook_group', 'photography groups', null, 'idea', "A question from one photo lover to others: would you enjoy one small photo challenge a day, the same one for every city in the world? I built that. And for the launch, the best player wins a 7-day trip that I'm paying for. I'm keeping the destination secret until January 1: Vietnam, Japan or Mexico. What would you guess?", '{{link}}',
            'Photography groups. One per group, only with the admin\'s agreement. Reply = the first comment.'],
        ['f3', 'facebook_group', 'nomad / expat groups', null, 'idea', "If you could take a week in Vietnam, Japan or Mexico, which one? I'm asking because I'm giving one of them to a player of the app I'm building. I live abroad myself and made it for people who like discovering places through photos. Answer on January 1.", '{{link}}',
            'Digital nomad / expat groups. One per group, only with the admin\'s agreement. Reply = the first comment.'],

        ['s1', 'instagram_story', 'guess', '2026-12-10T20:00', 'ready', "Frame 1, to camera: \"You like photos and travel? I've got a plan for you.\"\nFrame 2: \"I'm sending one person away for 7 days. Mystery destination.\" + poll sticker: Vietnam / Japan / Mexico\nFrame 3: \"Guess and sign up here.\" + link sticker", null, self::STORY_LINK],
        ['s2', 'instagram_story', 'game', '2026-12-12T20:00', 'ready', "Frame 1: today's challenge card\nFrame 2: my own photo for it\nFrame 3: \"That's all you do. One photo a day. The best player gets the trip.\" + link sticker", null, self::STORY_LINK, "Today's challenge card + my photo"],
        ['s3', 'instagram_story', 'clue 1', '2026-12-14T20:00', 'ready', "Frame 1: \"A clue, because you asked.\"\nFrame 2: \"There, breakfast happens on the street.\"\nFrame 3: poll sticker again (Vietnam / Japan / Mexico) + link sticker", null, self::STORY_LINK],
        ['s4', 'instagram_story', 'results', '2026-12-17T20:00', 'ready', "Frame 1: \"{{guesses}} of you guessed.\"\nFrame 2: the results bars from the app\nFrame 3: \"Do you agree with them?\" + link sticker", null, self::STORY_LINK, 'Screenshot of the results bars'],
        ['s5', 'instagram_story', 'clue 2', '2026-12-21T20:00', 'ready', "Frame 1: \"A clue, because you asked.\"\nFrame 2: \"There, crossing the road is a skill you learn on day one.\"\nFrame 3: poll sticker again (Vietnam / Japan / Mexico) + link sticker", null, self::STORY_LINK],
        ['s6', 'instagram_story', 'countdown', '2026-12-25T20:00', 'ready', "Frame 1: countdown sticker to January 1, 14:00 UTC\nFrame 2: \"One week before I tell you where.\"\nFrame 3: link sticker", null, self::STORY_LINK],
        ['s7', 'instagram_story', 'clue 3', '2026-12-28T20:00', 'ready', "Frame 1: \"A clue, because you asked.\"\nFrame 2: \"The coffee takes its time. Drop by drop.\"\nFrame 3: poll sticker again (Vietnam / Japan / Mexico) + link sticker", null, self::STORY_LINK],
        ['s8', 'instagram_story', 'countdown', '2026-12-31T20:00', 'ready', "Frame 1: \"Tomorrow I tell you.\"\nFrame 2: poll sticker, last time (Vietnam / Japan / Mexico)\nFrame 3: link sticker", null, self::STORY_LINK],
    ];
}
