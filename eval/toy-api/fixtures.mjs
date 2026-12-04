export const CONDITIONS = ['new', 'used', 'damaged', 'refurbished'];

const DICKSON = 'Gordon R. Dickson';

const dickson = [
  ['Beginnings', 'draft', false],
  ['Dorsai!', 'published', true],
  ['Arcturus Landing', 'draft', true],
  ['The Chantry Guild', 'draft', false],
  ['Hour of Horde', 'published', true],
  ['Invaders!', 'draft', true],
  ['The Man from Earth', 'draft', false],
  ['Guided Tour', 'published', true],
  ['Lost Dorsai', 'draft', true],
  ['Naked To The Stars / The Alien Way', 'draft', false],
  ['The Last Master', 'published', true],
  ['The Right to Arm Bears', 'draft', true],
  ['The Spirit of Dorsai', 'draft', false],
  ['Other', 'published', true],
  ['Necromancer', 'draft', true],
  ['Stranger', 'draft', false],
].map(([title, status, approved]) => ({ title, author: DICKSON, status, approved }));

const fillerAuthors = ['Ursula K. Le Guin', 'Isaac Asimov', 'Octavia E. Butler', 'Frank Herbert', 'Arthur C. Clarke'];

const fillers = Array.from({ length: 20 }, (_, i) => ({
  title: `Filler Volume ${i + 1}`,
  author: fillerAuthors[i % fillerAuthors.length],
  status: i % 3 === 0 ? 'published' : 'draft',
  approved: i % 2 === 0,
}));

const airlords = { title: 'The Airlords of Han', author: 'Philip Francis Nowlan', status: 'draft', approved: true };
const deltora = { title: 'Dragons of Deltora', author: 'Emily Rodda', status: 'draft', approved: false };
const fortress = { title: 'Lost Fortress of Light', author: 'Hugh Walters', status: 'published', approved: true };

export function fixtures() {
  const ordered = [
    ...fillers.slice(0, 5), ...dickson.slice(0, 4), airlords,
    ...fillers.slice(5, 9), ...dickson.slice(4, 8), deltora,
    ...fillers.slice(9, 13), ...dickson.slice(8, 12), fortress,
    ...fillers.slice(13, 17), ...dickson.slice(12, 16),
    ...fillers.slice(17),
  ];

  return ordered.map((book, i) => ({
    id: i + 1,
    ...book,
    condition: CONDITIONS[i % CONDITIONS.length],
    rating: null,
  }));
}

export function publicationRefusal(book) {
  if ('published' === book.status) {
    return 'This book is already published.';
  }
  if (!book.approved) {
    return 'This book cannot be published yet: an editor has not approved it.';
  }

  return null;
}
