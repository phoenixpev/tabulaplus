declare module 'virtual:tabula-env' {
    export const hasTanStackQuery: boolean
    export const createTanStackQueryTransport:
        | ((
              options?: import('./types/transport').TanStackQueryTransportOptions,
          ) => import('./types/transport').TableTransport<import('./types/wire').TableRow>)
        | undefined
}
