import { httpClient } from '@/services/api';
import { Centrifuge } from 'centrifuge';

export const realtimeService = (() => {
  const listeners = new Map();
  let connected = false;
  let activeTenantId = null;
  let client = null;
  let subscriptions = [];

  async function fetchConfig() {
    const configResponse = await httpClient.get('/admin/realtime/config');
    return configResponse.data?.data || {};
  }

  async function fetchToken() {
    const tokenResponse = await httpClient.post('/admin/realtime/token', {});
    return tokenResponse.data?.data || {};
  }

  function publishName(ctx) {
    return ctx?.data?.event || ctx?.data?.name || ctx?.event || '';
  }

  function publishPayload(ctx) {
    const d = ctx?.data || {};
    return d.payload || d.data || d;
  }

  async function connect(tenantId) {
    await disconnect();
    activeTenantId = tenantId;
    const config = await fetchConfig();
    if (!config.enabled) {
      activeTenantId = null;
      return false;
    }
    const tokenData = await fetchToken();
    const clientId = tokenData.clientId || config.clientId;
    const channels = tokenData.channels || config.channels || {};
    const wsUrl = config.wsUrl;
    const connectionToken = tokenData.connectionToken;
    const subscriptionTokens = tokenData.subscriptionTokens || {};
    if (!clientId || !channels.dispatch || !channels.drivers || !wsUrl || !connectionToken) {
      throw new Error('Centrifugo realtime configuration is incomplete.');
    }

    client = new Centrifuge(wsUrl, {
      token: connectionToken,
      getToken: async () => {
        const fresh = await fetchToken();
        return fresh.connectionToken;
      },
    });

    client.on('connected', () => { connected = true; emit('realtime:connected', { tenantId: activeTenantId }); });
    client.on('disconnected', () => { connected = false; emit('realtime:disconnected', { tenantId: activeTenantId }); });

    const handlePublication = (ctx) => {
      const name = publishName(ctx);
      const data = publishPayload(ctx) || {};
      if (['driver.online', 'driver.offline', 'driver.on_trip', 'driver.location', 'driver.location.updated', 'availability.changed'].includes(name)) {
        emit('driver:presence', data);
      }
      const dispatchNames = [
        'dispatch.offered','dispatch.accepted','dispatch.cancelled','dispatch.stage.changed','dispatch.update',
        'DriverRequestSent','DispatchSearchStageChanged','RideAccepted','RideRejected','DriverWentOffline','ride.status',
        'sos.created','sos.updated',
        'request.created','request.sent','request.accepted','request.rejected','request.cancelled_by_driver','request.cancelled_by_call_center','request.expired','request.driver_unavailable'
      ];
      if (dispatchNames.includes(name)) {
        emit('dispatch:update', { name, data });
      }
    };

    const driverSub = client.newSubscription(channels.drivers, {
      token: subscriptionTokens[channels.drivers],
      getToken: async () => {
        const fresh = await fetchToken();
        return (fresh.subscriptionTokens || {})[channels.drivers];
      },
    });
    driverSub.on('publication', handlePublication);
    driverSub.subscribe();
    subscriptions.push(driverSub);

    // Dispatch channel is optional for admins; subscribe when present.
    if (channels.dispatch && channels.dispatch !== channels.drivers) {
      const dispatchSub = client.newSubscription(channels.dispatch, {
        token: subscriptionTokens[channels.dispatch],
        getToken: async () => {
          const fresh = await fetchToken();
          return (fresh.subscriptionTokens || {})[channels.dispatch];
        },
      });
      dispatchSub.on('publication', handlePublication);
      dispatchSub.subscribe();
      subscriptions.push(dispatchSub);
    }

    client.connect();
    return true;
  }

  async function disconnect() {
    try {
      for (const sub of subscriptions) {
        try { sub.unsubscribe?.(); sub.removeAllListeners?.(); } catch (_) {}
      }
      subscriptions = [];
      if (client) {
        client.removeAllListeners?.();
        client.disconnect();
      }
    } finally {
      client = null;
      connected = false;
      activeTenantId = null;
    }
  }

  function isConfigured() {
    return Boolean(client);
  }

  function getConnectionInfo() {
    return {
      connected,
      mode: isConfigured() ? 'centrifugo' : 'polling',
      channelPrefix: activeTenantId ? `tenant:${activeTenantId}` : 'unbound',
    };
  }

  function on(event, callback) {
    if (!listeners.has(event)) {
      listeners.set(event, new Set());
    }
    listeners.get(event).add(callback);
    return () => {
      listeners.get(event)?.delete(callback);
    };
  }

  function emit(event, payload) {
    const callbacks = listeners.get(event);
    if (!callbacks) return;
    callbacks.forEach((cb) => cb(payload));
  }

  return { connect, disconnect, isConfigured, getConnectionInfo, on, emit };
})();
