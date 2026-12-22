import { aiConfig } from '../../../testing/ai-config-testing';
import { connectionSetup } from './connection-setup';

describe('connectionSetup', () => {
  const modelless = aiConfig({ id: 1 });
  const usable = aiConfig({ id: 2, model: 'gpt-4o', ready: true });

  it('is missing without connections', () => {
    expect(connectionSetup([])).toEqual({ state: 'missing' });
  });

  it('names the first connection when none has a model', () => {
    expect(connectionSetup([modelless, aiConfig({ id: 3 })])).toEqual({
      state: 'modelless',
      connection: modelless,
    });
  });

  it('is inactive when a connection has a model but none is active', () => {
    expect(connectionSetup([modelless, usable])).toEqual({ state: 'inactive' });
  });

  it('is ready when the active connection has a model', () => {
    expect(connectionSetup([modelless, { ...usable, active: true }])).toEqual({ state: 'ready' });
  });
});
