import { AiConfig } from './ai-settings.service';

/** What an account's AI setup still needs before a feature can use it. */
export type ConnectionSetup =
  | { readonly state: 'missing' }
  | { readonly state: 'modelless'; readonly connection: AiConfig }
  | { readonly state: 'inactive' }
  | { readonly state: 'ready' };

export function connectionSetup(connections: readonly AiConfig[]): ConnectionSetup {
  if (connections.length === 0) return { state: 'missing' };
  if (connections.some((connection) => connection.active && connection.ready)) {
    return { state: 'ready' };
  }
  if (connections.some((connection) => connection.ready)) return { state: 'inactive' };

  return { state: 'modelless', connection: connections[0] };
}
