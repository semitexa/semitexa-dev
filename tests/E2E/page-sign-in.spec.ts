import { expect, test } from '@playwright/test';
import { staysHere } from '../../resources/page-check/sign-in';

/** Where an account may be sent over plain http (resources/page-check/sign-in.ts). */
const LAPTOP = [{ address: '127.0.0.1', cidr: '127.0.0.1/8' }, { address: '192.168.1.20', cidr: '192.168.1.20/24' }, { address: '172.18.0.1', cidr: '172.18.0.1/16' }];
const CONTAINER = [{ address: '127.0.0.1', cidr: '127.0.0.1/8' }, { address: '172.18.0.5', cidr: '172.18.0.5/16' }, { address: 'fd00:18::5', cidr: 'fd00:18::5/64' }];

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
        expect([staysHere(address, LAPTOP, false), staysHere(address, CONTAINER, true)]).toEqual([onLaptop, inContainer]);
    });
}

test('where this runs is known', () => {
    expect([staysHere('127.0.0.1'), staysHere('203.0.113.7')]).toEqual([true, false]);
});
