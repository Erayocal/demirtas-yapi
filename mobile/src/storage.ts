import AsyncStorage from '@react-native-async-storage/async-storage';
import type { SyncData } from './api';
import type { QueuedOrder, QueuedPayment, Store } from './queue';

// Müşteri/ürün listesi ve sipariş kuyruğu cihazda saklanır: uygulama kapanıp açılsa veya internet olmasa da kaybolmaz.
export const queueStore: Store = {
  async load() { return JSON.parse((await AsyncStorage.getItem('order_queue')) ?? '[]') as QueuedOrder[]; },
  async save(q) { await AsyncStorage.setItem('order_queue', JSON.stringify(q)); },
};

export const paymentStore: Store<QueuedPayment> = {
  async load() { return JSON.parse((await AsyncStorage.getItem('payment_queue')) ?? '[]') as QueuedPayment[]; },
  async save(q) { await AsyncStorage.setItem('payment_queue', JSON.stringify(q)); },
};

export const cache = {
  async load(): Promise<SyncData | null> { const s = await AsyncStorage.getItem('sync_cache'); return s ? JSON.parse(s) : null; },
  save: (d: SyncData) => AsyncStorage.setItem('sync_cache', JSON.stringify(d)),
  async user(): Promise<{ id: number; name: string } | null> { const s = await AsyncStorage.getItem('user'); return s ? JSON.parse(s) : null; },
  saveUser: (u: { id: number; name: string }) => AsyncStorage.setItem('user', JSON.stringify(u)),
  clear: () => AsyncStorage.multiRemove(['sync_cache', 'user']),   // kuyruk bilerek silinmez: gönderilmemiş sipariş kaybolmasın
};
