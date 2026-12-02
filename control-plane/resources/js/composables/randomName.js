/**
 * A name such as calm-heron, for a server or a cluster: lowercase words and a dash, so it fits the name rule
 * (up to 31 lowercase letters, digits and dashes). Not unique on its own; the form checks it like a typed name.
 */
const ADJECTIVES = ['amber', 'bold', 'brisk', 'calm', 'clear', 'cool', 'crisp', 'eager', 'fair', 'fleet', 'gentle', 'glad', 'keen', 'kind', 'lucid', 'merry', 'misty', 'noble', 'proud', 'quick', 'quiet', 'rapid', 'sharp', 'shy', 'silent', 'solid', 'steady', 'still', 'sunny', 'swift', 'tidy', 'vivid', 'warm', 'wild', 'wise'];
const NOUNS = ['badger', 'birch', 'brook', 'cedar', 'comet', 'crane', 'delta', 'falcon', 'fern', 'finch', 'fjord', 'glade', 'harbor', 'hawk', 'heron', 'lark', 'maple', 'marsh', 'meadow', 'otter', 'owl', 'pine', 'raven', 'reef', 'ridge', 'river', 'robin', 'sparrow', 'spruce', 'summit', 'tern', 'tide', 'willow', 'wren'];

const pick = (list) => list[Math.floor(Math.random() * list.length)];

export function randomName() {
    return `${pick(ADJECTIVES)}-${pick(NOUNS)}`;
}
