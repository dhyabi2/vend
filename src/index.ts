import { ModuleProvider, Modules } from '@medusajs/framework/utils';

import NanoProviderService from './service';

export { NanoProviderService };
export * from './nano-core';

export default ModuleProvider(Modules.PAYMENT, {
    services: [NanoProviderService],
});
