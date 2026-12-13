import { aCommentPost, anEntryComment } from '../../../../testing/entry-testing';
import { EntryCommentDto } from '../../entry-comment';
import { withReply, withoutReply } from './thread-edits';

const commentAt = (address: string, depth: number, replies = 0): EntryCommentDto =>
  anEntryComment({
    html: address,
    depth,
    post: aCommentPost({ address, counts: { likes: 0, reposts: 0, replies, quotes: null } }),
  });

const shape = (comments: EntryCommentDto[]) =>
  comments.map((comment) => `${comment.html}@${comment.depth}`);

describe('thread edits', () => {
  const thread = [commentAt('a', 0, 1), commentAt('a1', 1), commentAt('b', 0)];

  it('puts a reply to the post at the top', () => {
    expect(shape(withReply(thread, null, commentAt('new', 3)))).toEqual([
      'new@0',
      'a@0',
      'a1@1',
      'b@0',
    ]);
  });

  it('puts a reply to a comment right under it, one level deeper, and counts it there', () => {
    const edited = withReply(thread, 'a', commentAt('new', 0));

    expect(shape(edited)).toEqual(['a@0', 'new@1', 'a1@1', 'b@0']);
    expect(edited[0].post?.counts.replies).toBe(2);
  });

  it('puts a Lemmy reply right under the comment whose vote address it answers', () => {
    const lemmy = (address: string, depth: number) =>
      anEntryComment({
        html: address,
        depth,
        score: 1,
        vote: { address, myVote: 0, canReply: true, isOwn: false },
      });
    const comments = [lemmy('a', 0), lemmy('a1', 1), lemmy('b', 0)];

    expect(shape(withReply(comments, 'a', lemmy('new', 0)))).toEqual([
      'a@0',
      'new@1',
      'a1@1',
      'b@0',
    ]);
  });

  it('drops a reply whose parent is no longer shown', () => {
    expect(withReply(thread, 'gone', commentAt('new', 0))).toBe(thread);
  });

  it('removes a comment with the replies under it, and nothing else', () => {
    expect(shape(withoutReply(thread, 'a'))).toEqual(['b@0']);
    expect(shape(withoutReply(thread, 'a1'))).toEqual(['a@0', 'b@0']);
    expect(shape(withoutReply(thread, 'b'))).toEqual(['a@0', 'a1@1']);
    expect(withoutReply(thread, 'gone')).toBe(thread);
  });

  it('counts one reply less on the comment a removed reply answered', () => {
    const nested = [
      commentAt('a', 0, 1),
      commentAt('a1', 1, 1),
      commentAt('a11', 2),
      commentAt('b', 0),
    ];

    const edited = withoutReply(nested, 'a11');

    expect(edited.map((comment) => comment.post?.counts.replies)).toEqual([1, 0, 0]);
  });
});
