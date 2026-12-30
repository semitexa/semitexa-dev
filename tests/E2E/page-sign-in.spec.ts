import { expect, test } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'node:fs';
import { onABridge, privateWay, staysHere } from '../../resources/page-check/sign-in';

/** Where an account may be sent over plain http (resources/page-check/sign-in.ts). */
const LOOPBACK = [{ address: '127.0.0.1', cidr: '127.0.0.1/8' }];
const LAPTOP = { lo: LOOPBACK, wlan0: [{ address: '192.168.1.20', cidr: '192.168.1.20/24' }], docker0: [{ address: '172.18.0.1', cidr: '172.18.0.1/16' }] };
const CONTAINER = { lo: LOOPBACK, eth0: [{ address: '172.18.0.5', cidr: '172.18.0.5/16' }, { address: 'fd00:18::5', cidr: 'fd00:18::5/64' }] };

for (const [address, onLaptop, inContainer] of [
    ['127.0.0.1', true, true],
    ['127.0.0.53', true, true],
    ['::1', true, true],
    ['192.168.1.20', true, false],
    ['192.168.1.21', false, false],
    ['172.18.0.5', false, true],
    ['172.18.9.9', false, true],
    ['172.19.0.2', false, false],
    ['fd00:18::9', false, true],
    ['fd00:19::9', false, false],
    ['10.0.0.8', false, false],
    ['203.0.113.7', false, false],
    ['shop.example.test', false, false],
] as const) {
    test(`${address} is ${onLaptop ? '' : 'not '}this machine, and ${inContainer ? '' : 'not '}the container's network`, () => {
        expect([staysHere(address, LAPTOP, () => false), staysHere(address, CONTAINER, (name) => name === 'eth0')]).toEqual([onLaptop, inContainer]);
    });
}

/** What Linux says of an interface, as measured in containers of each kind. */
for (const [kind, ifindex, iflink, expected] of [
    ['of a container on a bridge', '2', '14707', true],
    ['of a container on the network of the host', '3', '3', false],
    ['of a tunnel, which has no peer', '4', '0', false],
    ['that cannot be read', '', '14707', false],
] as const) {
    test(`the interface ${kind} is ${expected ? '' : 'not '}on a network of containers`, ({}, info) => {
        const sys = info.outputPath('net');
        mkdirSync(`${sys}/eth0`, { recursive: true });
        for (const [file, content] of Object.entries({ ifindex, iflink })) writeFileSync(`${sys}/eth0/${file}`, `${content}\n`);

        expect([onABridge('eth0', sys, [sys]), onABridge('eth0', sys, [`${sys}/none`]), onABridge('eth1', sys, [sys])]).toEqual([expected, false, false]);
    });
}

test('where this runs is known', () => {
    expect([staysHere('127.0.0.1'), staysHere('203.0.113.7')]).toEqual([true, false]);
});

test('the account goes over plain http to this machine alone, whatever host the page is opened at', async () => {
    const neighbour = ['10.9.8.7', '172.30.9.7', '192.168.213.7'].find((address) => !staysHere(address));
    expect(neighbour).toBeDefined();

    const way = (opened: string, base: string) => privateWay(new URL(opened), base);
    expect(await Promise.all([
        way('http://shop.example.test/account', 'http://127.0.0.1:9502'),
        way('http://shop.example.test/account', 'http://[::1]:9502'),
        way('http://shop.example.test/account', `http://${neighbour}:9502`),
        way('http://127.0.0.1/account', `http://${neighbour}:9502`),
        way('http://shop.example.test/account', 'http://nowhere.invalid'),
        way('https://shop.example.test/account', `https://${neighbour}`),
    ])).toEqual([true, true, false, false, false, true]);
});
